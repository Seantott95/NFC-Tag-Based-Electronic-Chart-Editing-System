<?php
// api/api_add_prescription.php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
header('Content-Type: application/json');

// --- Response Helper Function ---
function send_json_response($success, $message, $data = []) {
    echo json_encode(['success' => $success, 'message' => $message, 'data' => $data]);
    exit;
}

// --- Security Check ---
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'doctor') {
    send_json_response(false, 'Unauthorized. Please log in again.');
}

require_once '../db_setup.php'; // Use ../ to go up one directory
require_once '../audit_log_function.php'; // Use ../

if (!$conn) {
    error_log("Database connection failed in api_add_prescription.php");
    send_json_response(false, 'Database connection error.');
}

// --- Get User Info ---
$doctor_id = $_SESSION["user_id"];
$doctor_username = $_SESSION["username"];
$patient_id = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT);

if (!$patient_id) {
    send_json_response(false, 'Invalid Patient ID.');
}

try {
    // --- Handle Add Prescription (Copied from original file) ---
    $med_name = trim(filter_input(INPUT_POST, 'medication_name', FILTER_SANITIZE_STRING));
    $med_dosage = trim(filter_input(INPUT_POST, 'dosage', FILTER_SANITIZE_STRING));
    $med_route = trim(filter_input(INPUT_POST, 'route', FILTER_SANITIZE_STRING));
    $med_frequency = trim(filter_input(INPUT_POST, 'frequency', FILTER_SANITIZE_STRING));
    $med_instructions = trim(filter_input(INPUT_POST, 'instructions', FILTER_SANITIZE_STRING));
    $presc_err = '';

    if (empty($med_name) || empty($med_dosage) || empty($med_route) || empty($med_frequency)) {
        $presc_err = "Medication, Dosage, Route, and Frequency are required.";
    }

    if (empty($presc_err)) {
        $sql = "INSERT INTO prescriptions (patient_id, medication_name, dosage, route, frequency, instructions, prescribed_by_doctor_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')";
        $stmt = $conn->prepare($sql);
        if (!$stmt) throw new Exception("Prepare failed (Add Prescription): " . $conn->error);
        
        $stmt->bind_param("isssssi", $patient_id, $med_name, $med_dosage, $med_route, $med_frequency, $med_instructions, $doctor_id);
        
        if ($stmt->execute()) {
            $new_presc_id = $conn->insert_id;
            log_audit($conn, $doctor_id, $doctor_username, 'ADD_PRESCRIPTION', 'Patient', $patient_id, "Prescribed {$med_name} {$med_dosage} (Presc ID: {$new_presc_id})");
            send_json_response(true, 'Prescription added successfully.');
        } else {
            throw new Exception("Execute failed (Add Prescription): " . $stmt->error);
        }
        $stmt->close();
    } else {
        send_json_response(false, $presc_err);
    }

} catch (Exception $e) {
    error_log("API Error (api_add_prescription): " . $e->getMessage());
    send_json_response(false, 'An error occurred: ' . $e->getMessage());
}
closeDbConnection($conn);
?>
