<?php
// api/api_add_lab_order.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
header('Content-Type: application/json');

function send_json_response($success, $message, $data = []) {
    echo json_encode(['success' => $success, 'message' => $message, 'data' => $data]);
    exit;
}

if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'doctor') {
    send_json_response(false, 'Unauthorized.');
}

require_once '../db_setup.php';
require_once '../audit_log_function.php';

if (!$conn) { send_json_response(false, 'Database connection error.'); }

$doctor_id = $_SESSION["user_id"];
$doctor_username = $_SESSION["username"];
$patient_id = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT);

if (!$patient_id) { send_json_response(false, 'Invalid Patient ID.'); }

try {
    $test_name = trim(filter_input(INPUT_POST, 'test_name', FILTER_SANITIZE_STRING));
    $notes = trim(filter_input(INPUT_POST, 'notes', FILTER_SANITIZE_STRING));

    if (empty($test_name)) {
        send_json_response(false, 'Test Name is required.');
    }

    // --- FIX: Removed 'ordered_by_doctor_id' as it does not exist in your table ---
    // We will use NOW() for the collection_datetime as a placeholder
    $sql = "INSERT INTO lab_results (patient_id, test_name, notes, status, collection_datetime) 
            VALUES (?, ?, ?, 'Pending', NOW())";
            
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed: ". $conn->error);

    // --- FIX: Updated bind_param to match the new SQL (removed the doctor_id) ---
    $stmt->bind_param("iss", $patient_id, $test_name, $notes);
    
    if ($stmt->execute()) {
        log_audit($conn, $doctor_id, $doctor_username, 'ADD_LAB_ORDER', 'Patient', $patient_id, "Ordered Lab: {$test_name}");
        send_json_response(true, 'Lab test ordered successfully.');
    } else {
        throw new Exception("Execute failed: ". $stmt->error);
    }
    $stmt->close();

} catch (Exception $e) {
    error_log("API Error (api_add_lab_order): ". $e->getMessage());
    send_json_response(false, 'An error occurred: '. $e->getMessage());
}
closeDbConnection($conn);
?>

