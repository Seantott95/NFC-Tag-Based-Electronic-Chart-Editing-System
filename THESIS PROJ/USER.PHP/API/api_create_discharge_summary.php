<?php
// api/api_create_discharge_summary.php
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
    // --- THIS IS THE FIX ---
    // Get data from the form POST, matching the field names in your screenshot
    
    // We assume the field names are 'reason_for_admission' and 'hospital_course'
    // instead of the old 'diagnosis_course'
    $reason_for_admission = trim(filter_input(INPUT_POST, 'reason_for_admission', FILTER_SANITIZE_STRING));
    $hospital_course = trim(filter_input(INPUT_POST, 'hospital_course', FILTER_SANITIZE_STRING));
    
    $condition_at_discharge = trim(filter_input(INPUT_POST, 'discharge_condition', FILTER_SANITIZE_STRING));
    $discharge_medications = trim(filter_input(INPUT_POST, 'discharge_medications', FILTER_SANITIZE_STRING));
    $follow_up_instructions = trim(filter_input(INPUT_POST, 'follow_up_instructions', FILTER_SANITIZE_STRING));

    // Combine the two text fields into one for the database
    $final_diagnosis_summary = "Reason for Admission: " . $reason_for_admission . "\n\n" . "Hospital Course: " . $hospital_course;

    // Basic validation
    // We check the new variables
    if (empty($reason_for_admission) || empty($hospital_course) || empty($condition_at_discharge) || empty($follow_up_instructions)) {
        send_json_response(false, 'Reason for Admission, Hospital Course, Condition, and Follow-up Instructions are required.');
    }

    /* * --- THIS IS THE FIX (Part 2) ---
    * We are mapping the *new* form fields to the correct database column names:
    * - $final_diagnosis_summary (from form) -> 'final_diagnosis' (in DB)
    * - $condition_at_discharge (from form) -> 'condition_at_discharge' (in DB)
    * - $discharge_medications (from form) -> 'discharge_instructions' (in DB)
    * - $follow_up_instructions (from form) -> 'follow_up_details' (in DB)
    */

    $sql = "INSERT INTO discharge_summaries 
                (patient_id, physician_id, discharge_date, 
                 final_diagnosis, condition_at_discharge, 
                 discharge_instructions, follow_up_details) 
            VALUES (?, ?, NOW(), ?, ?, ?, ?)";
            
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed: ". $conn->error);

    // Bind parameters to the correct variables
    $stmt->bind_param("iissss", 
        $patient_id, 
        $doctor_id, 
        $final_diagnosis_summary,   // -> final_diagnosis
        $condition_at_discharge,    // -> condition_at_discharge
        $discharge_medications,     // -> discharge_instructions
        $follow_up_instructions     // -> follow_up_details
    );
    
    if ($stmt->execute()) {
        log_audit($conn, $doctor_id, $doctor_username, 'CREATE_DISCHARGE_SUMMARY', 'Patient', $patient_id, "Discharge summary created.");
        send_json_response(true, 'Discharge summary saved successfully.');
    } else {
        throw new Exception("Execute failed: ". $stmt->error);
    }
    $stmt->close();

} catch (Exception $e) {
    error_log("API Error (api_create_discharge_summary): ". $e->getMessage());
    send_json_response(false, 'An error occurred: '. $e->getMessage());
}
closeDbConnection($conn);
?>

