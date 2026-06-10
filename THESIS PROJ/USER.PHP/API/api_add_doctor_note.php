<?php
// api/api_add_doctor_note.php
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

require_once '../db_setup.php'; // Use ../
require_once '../audit_log_function.php'; // Use ../

if (!$conn) {
    error_log("Database connection failed in api_add_doctor_note.php");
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
    // --- Handle Add Progress Note (Copied from original file) ---
    $note_type = filter_input(INPUT_POST, 'note_type', FILTER_SANITIZE_STRING);
    $note_text = trim(filter_input(INPUT_POST, 'note_text', FILTER_SANITIZE_STRING));

    if (!empty($note_text) && in_array($note_type, ['Doctor Order', 'Doctor Note'])) {
        $sql_note = "INSERT INTO progress_notes (patient_id, note_type, note_text, created_by_user_id) VALUES (?, ?, ?, ?)";
        $stmt_note = $conn->prepare($sql_note);
        if (!$stmt_note) throw new Exception("Prepare failed (Add Note): " . $conn->error);
        
        $stmt_note->bind_param("issi", $patient_id, $note_type, $note_text, $doctor_id);
        
        if ($stmt_note->execute()) {
            log_audit($conn, $doctor_id, $doctor_username, 'ADD_PROGRESS_NOTE', 'Patient', $patient_id, "Added {$note_type}");
            send_json_response(true, 'Progress note added.');
        } else {
            throw new Exception("Execute failed (Add Note): " . $stmt_note->error);
        }
        $stmt_note->close();
    } else {
        send_json_response(false, 'Note text cannot be empty or note type is invalid.');
    }

} catch (Exception $e) {
    error_log("API Error (api_add_doctor_note): " . $e->getMessage());
    send_json_response(false, 'An error occurred: ' . $e->getMessage());
}
closeDbConnection($conn);
?>
