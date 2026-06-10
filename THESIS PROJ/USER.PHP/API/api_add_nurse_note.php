<?php
// api/api_add_nurse_note.php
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
    error_log("Database connection failed in api_add_nurse_note.php");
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
    // --- Handle Add Nurse Note (Copied from original file) ---
    $note_text = trim(filter_input(INPUT_POST, 'note_text', FILTER_SANITIZE_STRING));
    
    if (!empty($note_text)) {
        $sql_note = "INSERT INTO progress_notes (patient_id, note_type, note_text, created_by_user_id) VALUES (?, 'Nurse Note', ?, ?)";
        $stmt_note = $conn->prepare($sql_note);
        if (!$stmt_note) throw new Exception("Prepare failed (Add Nurse Note): " . $conn->error);
        
        $stmt_note->bind_param("isi", $patient_id, $note_text, $nurse_id);
        
        if ($stmt_note->execute()) {
            log_audit($conn, $nurse_id, $nurse_username, 'ADD_NURSE_NOTE', 'Patient', $patient_id, "Nurse note added");
            send_json_response(true, 'Nurse note added.');
        } else {
            throw new Exception("Execute failed (Add Nurse Note): " . $stmt_note->error);
        }
        $stmt_note->close();
    } else {
        send_json_response(false, 'Note text cannot be empty.');
    }

} catch (Exception $e) {
    error_log("API Error (api_add_nurse_note): " . $e->getMessage());
    send_json_response(false, 'An error occurred: ' . $e->getMessage());
}
closeDbConnection($conn);
?>
