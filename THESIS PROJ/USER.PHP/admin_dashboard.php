<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Check if user is logged in and is an admin
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'admin') {
    header("location: login.php");
    exit;
}
// Session Timeout Check
$timeout_duration = 1800;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
    session_unset(); session_destroy(); header("location: login.php?timeout=true"); exit;
}
$_SESSION['last_activity'] = time();

// Include database connection and audit function
require_once 'db_setup.php';
require_once 'audit_log_function.php';

$admin_id = $_SESSION["user_id"];
$admin_username = $_SESSION["username"];
$message = '';
$users = [];
$patients = [];
$doctors = [];
$audit_logs = [];
$status_code = ''; // Used for redirects

// --- NEW: Handle Status Messages from URL ---
if (isset($_GET['status'])) {
    $status = $_GET['status'];
    $error_detail = isset($_GET['error']) ? htmlspecialchars(urldecode($_GET['error'])) : 'Please check your input.';
    
    switch ($status) {
        // User Actions
        case 'deactivate_success': $message = "<div class='message success'>User successfully deactivated.</div>"; break;
        case 'activate_success': $message = "<div class='message success'>User successfully activated.</div>"; break;
        case 'status_fail': $message = "<div class='message error'>User status was not changed or user not found.</div>"; break;
        case 'status_error': $message = "<div class='message error'>An error occurred while updating user status.</div>"; break;
        // NEW User Delete Status
        case 'user_delete_success': $message = "<div class='message success'>User successfully deleted.</div>"; break;
        case 'user_delete_fail': $message = "<div class='message error'>Error: Could not delete user. They may still be assigned to patient records.</div>"; break;

        // Add User Actions
        case 'user_add_success': $message = "<div class='message success'>User created successfully.</div>"; break;
        case 'user_add_fail_validation': $message = "<div class='message error'>User creation failed: {$error_detail}</div>"; break;
        case 'user_add_fail_exists': $message = "<div class='message error'>Error: Username, Employee ID, or Email already exists.</div>"; break;
        case 'user_add_fail_hash': $message = "<div class='message error'>Security Error: Could not hash password.</div>"; break;
        
        // Add Patient Actions
        case 'patient_add_success': $message = "<div class='message success'>Patient added successfully.</div>"; break;
        case 'patient_add_fail_validation': $message = "<div class='message error'>Patient creation failed: {$error_detail}</div>"; break;
        case 'patient_add_fail_nfc_exists': $message = "<div class='message error'>Error: The provided NFC Tag UID is already in use.</div>"; break;
        
        // Edit Patient Actions
        case 'patient_edit_success': $message = "<div class='message success'>Patient record updated successfully.</div>"; break;
        case 'patient_edit_fail_validation': $message = "<div class='message error'>Patient update failed: {$error_detail}</div>"; break;
        case 'patient_edit_fail_nfc_exists': $message = "<div class='message error'>Error: The provided NFC Tag UID is already in use by another patient.</div>"; break;
        case 'patient_edit_fail_error': $message = "<div class='message error'>Error updating patient record.</div>"; break;

        // Delete Patient Actions
        case 'patient_delete_success': $message = "<div class='message success'>Patient record deleted successfully.</div>"; break;
        case 'patient_delete_fail': $message = "<div class='message error'>Error: Could not delete patient record. It may be in use by other records (e.g., vitals, notes).</div>"; break;
    }
}


// --- [MOVED UP] HANDLE ALL ACTIONS (GET and POST) BEFORE FETCHING DATA ---

// --- Handle User Activate/Deactivate Action ---
if ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['action']) && ($_GET['action'] == 'deactivate' || $_GET['action'] == 'activate') && isset($_GET['user_id'])) {
    $user_id_to_toggle = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
    $new_status = ($_GET['action'] == 'activate') ? 1 : 0;
    $action_verb = ($new_status == 1) ? 'activated' : 'deactivated';
    $status_code = '';

    if ($user_id_to_toggle === false || $user_id_to_toggle <= 0) {
        $status_code = "status_fail";
    } elseif ($user_id_to_toggle == $admin_id) {
        $status_code = "status_error"; // Cannot change self
    } else {
        try {
            $sql_toggle = "UPDATE users SET is_active = ? WHERE id = ?";
            $stmt_toggle = $conn->prepare($sql_toggle);
            if (!$stmt_toggle) throw new Exception("Prepare failed (Toggle Status): " . $conn->error);
            $stmt_toggle->bind_param("ii", $new_status, $user_id_to_toggle);
            if ($stmt_toggle->execute()) {
                if ($stmt_toggle->affected_rows > 0) {
                    $status_code = ($new_status == 1) ? "activate_success" : "deactivate_success";
                    log_audit($conn, $admin_id, $admin_username, strtoupper($action_verb) . '_USER', 'User', $user_id_to_toggle, "Status changed to {$new_status}");
                } else { $status_code = "status_fail"; }
            } else { throw new Exception("Execute failed (Toggle Status): " . $stmt_toggle->error); }
            $stmt_toggle->close();
        } catch (Exception $e) {
            $status_code = "status_error";
            error_log("Toggle User Status Error (ID: {$user_id_to_toggle}): " . $e->getMessage());
        }
    }
     header("Location: admin_dashboard.php?status=" . $status_code);
     exit;
}

// --- Handle User Delete Action ---
if ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['action']) && $_GET['action'] == 'delete_user' && isset($_GET['user_id'])) {
    $user_id_to_delete = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
    $status_code = '';

    if ($user_id_to_delete === false || $user_id_to_delete <= 0) {
        $status_code = "user_delete_fail"; // Invalid ID
    } elseif ($user_id_to_delete == $admin_id) {
        $status_code = "user_delete_fail"; // Cannot delete self
    } else {
        try {
            // Attempt to delete the user
            $sql_delete = "DELETE FROM users WHERE id = ?";
            $stmt_delete = $conn->prepare($sql_delete);
            if (!$stmt_delete) throw new Exception("Prepare failed (Delete User): " . $conn->error);
            $stmt_delete->bind_param("i", $user_id_to_delete);
            
            if ($stmt_delete->execute()) {
                if ($stmt_delete->affected_rows > 0) {
                    $status_code = "user_delete_success";
                    log_audit($conn, $admin_id, $admin_username, 'DELETE_USER', 'User', $user_id_to_delete, "User record deleted");
                } else {
                    $status_code = "user_delete_fail"; // Not found
                }
            } else { throw new Exception("Execute failed (Delete User): " . $stmt_delete->error); }
            $stmt_delete->close();
        } catch (Exception $e) {
            // Catch foreign key constraint errors (MySQL error 1451)
            if ($e->getCode() == 1451) {
                $status_code = "user_delete_fail"; // User has related records
            } else {
                $status_code = "user_delete_fail";
            }
            error_log("Delete User Error (ID: {$user_id_to_delete}): " . $e->getMessage());
        }
    }
    header("Location: admin_dashboard.php?status=" . $status_code);
    exit;
}

// --- Handle Patient Delete Action ---
if ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['action']) && $_GET['action'] == 'delete_patient' && isset($_GET['patient_id'])) {
    $patient_id_to_delete = filter_input(INPUT_GET, 'patient_id', FILTER_VALIDATE_INT);
    $status_code = '';

    if ($patient_id_to_delete) {
        try {
            $sql_delete = "DELETE FROM patients WHERE id = ?";
            $stmt_delete = $conn->prepare($sql_delete);
            if (!$stmt_delete) throw new Exception("Prepare failed (Delete Patient): " . $conn->error);
            $stmt_delete->bind_param("i", $patient_id_to_delete);
            if ($stmt_delete->execute()) {
                if ($stmt_delete->affected_rows > 0) {
                    $status_code = "patient_delete_success";
                    log_audit($conn, $admin_id, $admin_username, 'DELETE_PATIENT', 'Patient', $patient_id_to_delete, "Patient record deleted");
                } else {
                    $status_code = "patient_delete_fail"; // Not found
                }
            } else { throw new Exception("Execute failed (Delete Patient): " . $stmt_delete->error); }
            $stmt_delete->close();
        } catch (Exception $e) {
            // Catch foreign key constraint errors
            $status_code = "patient_delete_fail";
            error_log("Delete Patient Error (ID: {$patient_id_to_delete}): " . $e->getMessage());
        }
    } else {
        $status_code = "patient_delete_fail"; // Invalid ID
    }
    header("Location: admin_dashboard.php?status=" . $status_code);
    exit;
}


// --- Fetch Doctors for Patient Assignment Dropdown ---
try {
    $sql_doctors = "SELECT id, username, first_name, last_name FROM users WHERE role = 'doctor' AND is_active = 1 ORDER BY last_name, first_name";
    $result_doctors = $conn->query($sql_doctors);
    if ($result_doctors) { while ($doc_row = $result_doctors->fetch_assoc()) { $doctors[] = $doc_row; } }
    else { throw new Exception("Error fetching doctors list: " . $conn->error); }
} catch (Exception $e) {
    error_log("Admin Dashboard Error (Fetch Doctors): " . $e->getMessage());
    $message .= "<div class='message error'>Could not load doctors list.</div>";
}


// --- Handle Add New User ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_user'])) {
    $new_username = trim(filter_input(INPUT_POST, 'new_username', FILTER_SANITIZE_STRING));
    $new_password = trim($_POST['new_password']); // Get plain text password
    $confirm_password = trim($_POST['confirm_password']);
    $new_role = filter_input(INPUT_POST, 'new_role', FILTER_SANITIZE_STRING);
    $first_name = trim(filter_input(INPUT_POST, 'first_name', FILTER_SANITIZE_STRING));
    $last_name = trim(filter_input(INPUT_POST, 'last_name', FILTER_SANITIZE_STRING));
    $employee_id = trim(filter_input(INPUT_POST, 'employee_id', FILTER_SANITIZE_STRING));
    $department = trim(filter_input(INPUT_POST, 'department', FILTER_SANITIZE_STRING));
    $contact_number = trim(filter_input(INPUT_POST, 'contact_number', FILTER_SANITIZE_STRING));
    $email = trim(filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL));
    $license_number = trim(filter_input(INPUT_POST, 'license_number', FILTER_SANITIZE_STRING));
    $specialty = trim(filter_input(INPUT_POST, 'specialty', FILTER_SANITIZE_STRING));
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $user_err = '';
    $status_code = '';

    // (Validation...)
    if (empty($new_username)) { $user_err = "Username is required."; }
    elseif (empty($new_password)) { $user_err = "Password is required."; }
    elseif ($new_password !== $confirm_password) { $user_err = "Passwords do not match."; }
    elseif (strlen($new_password) < 8) { $user_err = "Password must have at least 8 characters."; }
    elseif (!in_array($new_role, ['nurse', 'doctor', 'admin'])) { $user_err = "Invalid role."; }
    elseif (empty($first_name) || empty($last_name)) { $user_err = "First/Last name required.";}
    elseif (empty($employee_id)) { $user_err = "Employee ID required."; }
    elseif ($email === false) { $user_err = "Invalid email format."; }
    elseif (userExists($conn, $new_username)) { $user_err = "Username already exists."; }

    if (empty($user_err)) {
        // $hashed_password = password_hash($new_password, PASSWORD_DEFAULT); // We are no longer hashing
        // if ($hashed_password === false) {
        //     $status_code = "user_add_fail_hash";
        // } else {
            try {
                $sql_insert_user = "INSERT INTO users (username, password, role, first_name, last_name, employee_id, department, contact_number, email, license_number, specialty, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt_insert = $conn->prepare($sql_insert_user);
                if (!$stmt_insert) throw new Exception("Prepare failed (Add User): " . $conn->error);
                
                // We are now binding $new_password (plain text)
                $stmt_insert->bind_param("sssssssssssi", $new_username, $new_password, $new_role, $first_name, $last_name, $employee_id, $department, $contact_number, $email, $license_number, $specialty, $is_active);
                
                if ($stmt_insert->execute()) {
                    $new_user_id = $conn->insert_id;
                    $status_code = "user_add_success";
                    log_audit($conn, $admin_id, $admin_username, 'ADD_USER', 'User', $new_user_id, "New user {$new_username}");
                } else { throw new Exception("Execute failed (Add User): " . $stmt_insert->error); }
                $stmt_insert->close();
            } catch (Exception $e) {
                 if ($conn->errno == 1062) { $status_code = "user_add_fail_exists"; }
                 else { $status_code = "user_add_fail_validation&error=" . urlencode($e->getMessage()); }
                 error_log("Add User Error: " . $e->getMessage());
            }
        // }
    } else { 
        $status_code = "user_add_fail_validation&error=" . urlencode($user_err);
    }
    header("Location: admin_dashboard.php?status=" . $status_code);
    exit;
}

// --- Handle Add New Patient ---
elseif ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_patient'])) {
    $p_first_name = trim(filter_input(INPUT_POST, 'p_first_name', FILTER_SANITIZE_STRING));
    $p_last_name = trim(filter_input(INPUT_POST, 'p_last_name', FILTER_SANITIZE_STRING));
    $p_nfc_uid = trim(filter_input(INPUT_POST, 'p_nfc_uid', FILTER_SANITIZE_STRING, FILTER_FLAG_NO_ENCODE_QUOTES));
    $p_dob = filter_input(INPUT_POST, 'p_dob', FILTER_SANITIZE_STRING);
    $p_gender = filter_input(INPUT_POST, 'p_gender', FILTER_SANITIZE_STRING);
    $p_address = trim(filter_input(INPUT_POST, 'p_address', FILTER_SANITIZE_STRING));
    $p_phone = trim(filter_input(INPUT_POST, 'p_phone', FILTER_SANITIZE_STRING));
    $p_emergency_name = trim(filter_input(INPUT_POST, 'p_emergency_name', FILTER_SANITIZE_STRING));
    $p_emergency_phone = trim(filter_input(INPUT_POST, 'p_emergency_phone', FILTER_SANITIZE_STRING));
    $p_date_admitted = filter_input(INPUT_POST, 'p_date_admitted', FILTER_SANITIZE_STRING);
    $p_diagnosis = trim(filter_input(INPUT_POST, 'p_diagnosis', FILTER_SANITIZE_STRING));
    $p_assigned_doctor_id = filter_input(INPUT_POST, 'p_assigned_doctor_id', FILTER_VALIDATE_INT);
    $p_allergies = trim(filter_input(INPUT_POST, 'p_allergies', FILTER_SANITIZE_STRING));
    $p_history = trim(filter_input(INPUT_POST, 'p_history', FILTER_SANITIZE_STRING));
    $patient_err = '';
    $status_code = '';

    // NEW: Stricter validation
    if (empty($p_first_name)) { $patient_err = "First Name is required."; }
    elseif (empty($p_last_name)) { $patient_err = "Last Name is required."; }
    elseif (empty($p_dob)) { $patient_err = "Date of Birth is required."; }
    elseif (empty($p_gender)) { $patient_err = "Gender is required."; }
    elseif (empty($p_date_admitted)) { $patient_err = "Date Admitted is required."; }
    elseif (empty($p_diagnosis)) { $patient_err = "Admitting Diagnosis is required."; }
    // (Add more required fields here)

    $admit_datetime = !empty($p_date_admitted) ? date('Y-m-d H:i:s', strtotime($p_date_admitted)) : date('Y-m-d H:i:s');
    $nfc_param = !empty($p_nfc_uid) ? $p_nfc_uid : null;

    if (empty($patient_err) && $nfc_param !== null) {
        // Check if NFC UID is provided and if it's unique
        $check_nfc_sql = "SELECT id FROM patients WHERE nfc_uid = ? LIMIT 1";
        $stmt_check_nfc = $conn->prepare($check_nfc_sql);
        if ($stmt_check_nfc) {
            $stmt_check_nfc->bind_param("s", $nfc_param);
            $stmt_check_nfc->execute();
            $stmt_check_nfc->store_result();
            if ($stmt_check_nfc->num_rows > 0) {
                $patient_err = "NFC Tag UID is already assigned to another patient.";
            }
            $stmt_check_nfc->close();
        } else {
            $patient_err = "Could not verify NFC UID uniqueness.";
            error_log("Admin Error: Prepare failed (check nfc_uid): " . $conn->error);
        }
    }

    if (empty($patient_err)) {
        try {
            $sql_p = "INSERT INTO patients (nfc_uid, first_name, last_name, date_of_birth, gender, address, phone_number,
                            emergency_contact_name, emergency_contact_phone, date_admitted, admitting_diagnosis,
                            assigned_doctor_id, allergies, medical_history)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt_p = $conn->prepare($sql_p);
             if (!$stmt_p) throw new Exception("Prepare failed (Add Patient): " . $conn->error);

            $doc_id_param = ($p_assigned_doctor_id && $p_assigned_doctor_id > 0) ? $p_assigned_doctor_id : null;
            $dob_param = !empty($p_dob) ? $p_dob : null;
            $gender_param = in_array($p_gender, ['Male', 'Female', 'Other']) ? $p_gender : null;

             // CORRECTED: "sssssssssssiss"
             $stmt_p->bind_param("sssssssssssiss",
                 $nfc_param, 
                 $p_first_name, $p_last_name, $dob_param, $gender_param, $p_address, $p_phone,
                 $p_emergency_name, $p_emergency_phone, $admit_datetime, $p_diagnosis,
                 $doc_id_param, $p_allergies, $p_history
            );


            if ($stmt_p->execute()) {
                $new_patient_id = $conn->insert_id;
                $status_code = "patient_add_success";
                 log_audit($conn, $admin_id, $admin_username, 'ADD_PATIENT', 'Patient', $new_patient_id, "New patient {$p_first_name} {$p_last_name} created (NFC UID: {$nfc_param}).");
            } else { throw new Exception("Execute failed (Add Patient): " . $stmt_p->error); }
            $stmt_p->close();
        } catch (Exception $e) {
             if ($conn->errno == 1062 && strpos($e->getMessage(), 'nfc_uid') !== false) { $status_code = "patient_add_fail_nfc_exists"; }
             else { $status_code = "patient_add_fail_validation&error=" . urlencode($e->getMessage()); }
             error_log("Add Patient Error: " . $e->getMessage());
        }
    } else { 
        $status_code = "patient_add_fail_validation&error=" . urlencode($patient_err);
    }
    header("Location: admin_dashboard.php?status=" . $status_code);
    exit;
}

// --- NEW: Handle Edit Patient ---
elseif ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['edit_patient'])) {
    // Get all form data
    $patient_id_to_edit = filter_input(INPUT_POST, 'edit_patient_id', FILTER_VALIDATE_INT);
    $p_first_name = trim(filter_input(INPUT_POST, 'p_first_name', FILTER_SANITIZE_STRING));
    $p_last_name = trim(filter_input(INPUT_POST, 'p_last_name', FILTER_SANITIZE_STRING));
    $p_nfc_uid = trim(filter_input(INPUT_POST, 'p_nfc_uid', FILTER_SANITIZE_STRING, FILTER_FLAG_NO_ENCODE_QUOTES));
    $p_dob = filter_input(INPUT_POST, 'p_dob', FILTER_SANITIZE_STRING);
    $p_gender = filter_input(INPUT_POST, 'p_gender', FILTER_SANITIZE_STRING);
    $p_address = trim(filter_input(INPUT_POST, 'p_address', FILTER_SANITIZE_STRING));
    $p_phone = trim(filter_input(INPUT_POST, 'p_phone', FILTER_SANITIZE_STRING));
    $p_emergency_name = trim(filter_input(INPUT_POST, 'p_emergency_name', FILTER_SANITIZE_STRING));
    $p_emergency_phone = trim(filter_input(INPUT_POST, 'p_emergency_phone', FILTER_SANITIZE_STRING));
    $p_date_admitted = filter_input(INPUT_POST, 'p_date_admitted', FILTER_SANITIZE_STRING);
    $p_diagnosis = trim(filter_input(INPUT_POST, 'p_diagnosis', FILTER_SANITIZE_STRING));
    $p_assigned_doctor_id = filter_input(INPUT_POST, 'p_assigned_doctor_id', FILTER_VALIDATE_INT);
    $p_allergies = trim(filter_input(INPUT_POST, 'p_allergies', FILTER_SANITIZE_STRING));
    $p_history = trim(filter_input(INPUT_POST, 'p_history', FILTER_SANITIZE_STRING));
    $patient_err = '';
    $status_code = '';

    // Validation
    if (empty($patient_id_to_edit)) { $patient_err = "Invalid Patient ID."; }
    elseif (empty($p_first_name)) { $patient_err = "First Name is required."; }
    elseif (empty($p_last_name)) { $patient_err = "Last Name is required."; }
    elseif (empty($p_dob)) { $patient_err = "Date of Birth is required."; }
    elseif (empty($p_gender)) { $patient_err = "Gender is required."; }
    elseif (empty($p_date_admitted)) { $patient_err = "Date Admitted is required."; }
    elseif (empty($p_diagnosis)) { $patient_err = "Admitting Diagnosis is required."; }

    $admit_datetime = !empty($p_date_admitted) ? date('Y-m-d H:i:s', strtotime($p_date_admitted)) : null;
    $nfc_param = !empty($p_nfc_uid) ? $p_nfc_uid : null;
    $doc_id_param = ($p_assigned_doctor_id && $p_assigned_doctor_id > 0) ? $p_assigned_doctor_id : null;
    $dob_param = !empty($p_dob) ? $p_dob : null;
    $gender_param = in_array($p_gender, ['Male', 'Female', 'Other']) ? $p_gender : null;

    // Check if NFC UID is unique (and not THIS patient)
    if (empty($patient_err) && $nfc_param !== null) {
        $check_nfc_sql = "SELECT id FROM patients WHERE nfc_uid = ? AND id != ? LIMIT 1";
        $stmt_check_nfc = $conn->prepare($check_nfc_sql);
        if ($stmt_check_nfc) {
            $stmt_check_nfc->bind_param("si", $nfc_param, $patient_id_to_edit);
            $stmt_check_nfc->execute();
            $stmt_check_nfc->store_result();
            if ($stmt_check_nfc->num_rows > 0) {
                $patient_err = "NFC Tag UID is already assigned to another patient.";
            }
            $stmt_check_nfc->close();
        } else { $patient_err = "Could not verify NFC UID uniqueness."; }
    }

    // If no errors, proceed with UPDATE
    if (empty($patient_err)) {
        try {
            $sql_update_p = "UPDATE patients SET 
                nfc_uid = ?, 
                first_name = ?, 
                last_name = ?, 
                date_of_birth = ?, 
                gender = ?, 
                address = ?, 
                phone_number = ?,
                emergency_contact_name = ?, 
                emergency_contact_phone = ?, 
                date_admitted = ?, 
                admitting_diagnosis = ?,
                assigned_doctor_id = ?, 
                allergies = ?, 
                medical_history = ?
            WHERE id = ?"; // 15 parameters total

            $stmt_p = $conn->prepare($sql_update_p);
            if (!$stmt_p) throw new Exception("Prepare failed (Edit Patient): " . $conn->error);

            // CORRECTED: "sssssssssssissi"
            $stmt_p->bind_param("sssssssssssissi",
                 $nfc_param, 
                 $p_first_name, $p_last_name, $dob_param, $gender_param, $p_address, $p_phone,
                 $p_emergency_name, $p_emergency_phone, $admit_datetime, $p_diagnosis,
                 $doc_id_param, $p_allergies, $p_history,
                 $patient_id_to_edit
            );

            if ($stmt_p->execute()) {
                if ($stmt_p->affected_rows > 0) {
                    $status_code = "patient_edit_success";
                    log_audit($conn, $admin_id, $admin_username, 'EDIT_PATIENT', 'Patient', $patient_id_to_edit, "Patient record updated");
                } else {
                    $status_code = "patient_edit_success"; // No error, just no change
                }
            } else { throw new Exception("Execute failed (Edit Patient): " . $stmt_p->error); }
            $stmt_p->close();
        } catch (Exception $e) {
             if ($conn->errno == 1062 && strpos($e->getMessage(), 'nfc_uid') !== false) { $status_code = "patient_edit_fail_nfc_exists"; }
             else { $status_code = "patient_edit_fail_error"; }
             error_log("Edit Patient Error: " . $e->getMessage());
        }
    } else {
        $status_code = "patient_edit_fail_validation&error=" . urlencode($patient_err);
    }
    header("Location: admin_dashboard.php?status=" . $status_code);
    exit;
}


// --- **** MOVED DATA FETCHING HERE **** ---
// This ensures all actions (Add, Edit, Delete) are completed BEFORE we get the lists.

// --- Fetch Existing Users ---
try {
    $sql_get_users = "SELECT id, username, role, first_name, last_name, employee_id, department, email, contact_number, is_active, created_at FROM users ORDER BY role, is_active DESC, username";
    $result_users = $conn->query($sql_get_users);
    if ($result_users) { while ($user_row = $result_users->fetch_assoc()) { $users[] = $user_row; } }
    else { throw new Exception("Error fetching users list: " . $conn->error); }
} catch (Exception $e) {
    error_log("Admin Dashboard Error (Fetch Users): " . $e->getMessage());
    $message .= "<div class='message error'>Could not load users list.</div>";
}

// --- Fetch Existing Patients (Get ALL data for edit modal) ---
try {
    $sql_get_patients = "SELECT p.*, u.username as doctor_username 
                         FROM patients p 
                         LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor' 
                         ORDER BY p.last_name, p.first_name";
    $result_patients = $conn->query($sql_get_patients);
    if ($result_patients) { 
        while ($patient_row = $result_patients->fetch_assoc()) { 
            $patients[] = $patient_row; 
        } 
    }
    else { throw new Exception("Error fetching patients list: " . $conn->error); }
} catch (Exception $e) {
     error_log("Admin Dashboard Error (Fetch Patients): " . $e->getMessage());
    $message .= "<div class='message error'>Could not load patients list.</div>";
}

// --- Fetch Recent Audit Logs ---
try {
    $sql_audit = "SELECT * FROM audit_log ORDER BY timestamp DESC LIMIT 20";
    $result_audit = $conn->query($sql_audit);
    if ($result_audit) { while ($log_row = $result_audit->fetch_assoc()) { $audit_logs[] = $log_row; } }
    else { throw new Exception("Error fetching audit logs: " . $conn->error); }
} catch (Exception $e) {
    error_log("Admin Dashboard Error (Fetch Audit): " . $e->getMessage());
    $audit_error_message = "<div class='message error'>Could not load recent audit logs.</div>";
}


// --- Close Connection ---
if (isset($conn) && $conn instanceof mysqli && $conn->thread_id) {
   closeDbConnection($conn);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - RTECES</title>
    <link rel="stylesheet" href="style.css">
     <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
     
     <!-- NEW: Styles for Edit Modal -->
     <style>
        .modal-backdrop {
            display: none; 
            position: fixed; 
            z-index: 1040; 
            left: 0;
            top: 0;
            width: 100%; 
            height: 100%; 
            overflow: auto; 
            background-color: rgba(0,0,0,0.5); 
            justify-content: center;
            align-items: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .modal-content {
            background-color: #fefefe;
            margin: auto; 
            padding: 30px;
            border: 1px solid #888;
            width: 100%;
            max-width: 800px; /* Wider modal for patient form */
            border-radius: 12px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.3);
            position: relative;
            max-height: 90vh; /* Max height */
            overflow-y: auto; /* Allow scrolling */
        }
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e9ecef;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .modal-header h2 {
            margin: 0;
            font-size: 1.5em;
            color: #1f2a4f;
        }
        .modal-close {
            color: #aaa;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
        }
        .modal-close:hover,
        .modal-close:focus {
            color: #000;
        }
        /* Make modal form rows responsive */
        .modal-body .form-row {
            display: flex;
            flex-wrap: wrap;
            gap: 25px;
            margin-bottom: 15px;
        }
         .modal-body .form-row .input-group {
            flex: 1;
            min-width: 200px;
            margin-bottom: 0;
         }
         /* Ensure labels are styled correctly inside modal */
         .modal-body .input-group label {
            display: block;
            margin-bottom: 6px;
            font-weight: 500;
            color: #495057;
            font-size: 0.9em;
         }
         .modal-footer {
            border-top: 1px solid #e9ecef;
            padding-top: 20px;
            margin-top: 20px;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
         }

         /* Responsive Header Fix (from style.css, in case not loaded) */
        @media (max-width: 768px) {
            .header-content {
                align-items: center;
            }
            .header-title {
                font-size: 1.3em;
            }
            .user-info {
                flex-wrap: wrap;
                justify-content: flex-end;
                gap: 8px;
            }
             .user-info span, .user-info a:not(.btn-logout) {
                font-size: 0.8em;
            }
             .user-info .btn-logout {
                 font-size: 0.7em;
                 padding: 5px 10px;
            }
            .dashboard-subtitle {
                font-size: 1em;
                text-align: left;
                padding-top: 8px;
            }
            .container {
                padding: 10px;
            }
        }
        @media (max-width: 480px) {
            .header-title {
                 font-size: 1.2em;
            }
            .user-info {
                gap: 5px;
            }
             .user-info span, .user-info a:not(.btn-logout) {
                 font-size: 0.9EM;
             }
         }
     </style>
    <script>
        function confirmStatusChange(userId, username, action) {
            return confirm(`Are you sure you want to ${action} user '${username}' (ID: ${userId})?`);
        }
        
        // --- NEW: JavaScript for Edit/Delete Patient ---
        function confirmDeletePatient(patientId, patientName) {
            // Use encodeURIComponent to handle names with quotes
            return confirm(`Are you sure you want to PERMANENTLY DELETE patient '${patientName}' (ID: ${patientId})?\n\nThis action cannot be undone and may affect related records.`);
        }
        
        // --- NEW: JavaScript for User Deletion ---
        function confirmDeleteUser(userId, username) {
            return confirm(`Are you sure you want to PERMANENTLY DELETE user '${username}' (ID: ${userId})?\n\nThis action cannot be undone. Associated records (like notes or vitals) may prevent deletion.`);
        }

        // NEW: Function to open the edit modal and populate it with data
        function openEditPatientModal(patient) {
            // patient object is passed as a JSON string, parse it
            const patientData = JSON.parse(decodeURIComponent(patient));

            // Populate the form fields
            document.getElementById('edit_patient_id').value = patientData.id;
            document.getElementById('edit_p_nfc_uid').value = patientData.nfc_uid || '';
            document.getElementById('edit_p_first_name').value = patientData.first_name;
            document.getElementById('edit_p_last_name').value = patientData.last_name;
            document.getElementById('edit_p_dob').value = patientData.date_of_birth;
            document.getElementById('edit_p_gender').value = patientData.gender || '';
            document.getElementById('edit_p_address').value = patientData.address || '';
            document.getElementById('edit_p_phone').value = patientData.phone_number || '';
            document.getElementById('edit_p_emergency_name').value = patientData.emergency_contact_name || '';
            document.getElementById('edit_p_emergency_phone').value = patientData.emergency_contact_phone || '';
            
            // Format datetime-local correctly (Y-m-d\TH:i)
            let admitDate = '';
            if (patientData.date_admitted) {
                // Need to convert 'YYYY-MM-DD HH:MM:SS' to 'YYYY-MM-DDTHH:MM'
                // Handle potential 'T' already in string from previous JS formatting
                const dt = new Date(patientData.date_admitted.replace(' ', 'T'));
                if (!isNaN(dt)) {
                    // Format to 'YYYY-MM-DDTHH:MM'
                    const y = dt.getFullYear();
                    const m = (dt.getMonth() + 1).toString().padStart(2, '0');
                    const d = dt.getDate().toString().padStart(2, '0');
                    const h = dt.getHours().toString().padStart(2, '0');
                    const min = dt.getMinutes().toString().padStart(2, '0');
                    admitDate = `${y}-${m}-${d}T${h}:${min}`;
                }
            }
            document.getElementById('edit_p_date_admitted').value = admitDate;

            document.getElementById('edit_p_diagnosis').value = patientData.admitting_diagnosis || '';
            document.getElementById('edit_p_assigned_doctor_id').value = patientData.assigned_doctor_id || '';
            document.getElementById('edit_p_allergies').value = patientData.allergies || '';
            document.getElementById('edit_p_history').value = patientData.medical_history || '';

            // Show the modal
            document.getElementById('editPatientModal').style.display = 'flex';
        }

        document.addEventListener('DOMContentLoaded', (event) => {
            // --- NEW: Prevent Enter key from submitting Add Patient form ---
            const addPatientForm = document.querySelector('form.add-patient-form');
            if(addPatientForm) {
                addPatientForm.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' && e.target.tagName !== 'TEXTAREA') {
                        e.preventDefault(); // Stop the form from submitting
                        
                        // Optional: move to the next field
                        const fields = Array.from(addPatientForm.querySelectorAll('input, select, textarea'));
                        const currentIndex = fields.indexOf(e.target);
                        if (currentIndex > -1 && (currentIndex + 1) < fields.length) {
                            // Find next visible, non-disabled element
                            let nextElement = fields[currentIndex + 1];
                            if(nextElement && (nextElement.offsetParent !== null || !nextElement.disabled)) {
                                nextElement.focus();
                            }
                        }
                    }
                });
            }

            // Close modal logic
            const modal = document.getElementById('editPatientModal');
            if(modal) {
                const closeBtn = modal.querySelector('.modal-close');
                closeBtn.onclick = function() {
                    modal.style.display = "none";
                }
                window.onclick = function(event) {
                    if (event.target == modal) {
                        modal.style.display = "none";
                    }
                }
            }
        });
    </script>
</head>
<body>
    <header class="main-header">
         <div class="header-content">
            <h1 class="header-title">RTECES</h1>
            <div class="user-info">
                <span>Welcome, <?php echo htmlspecialchars($admin_username); ?> (Admin)</span>
                 | <a href="profile.php">My Profile</a>
                | <a href="logout.php" class="btn btn-logout">Logout</a>
            </div>
        </div>
         <div class="dashboard-subtitle">Administrator Dashboard</div>
    </header>

    <div class="container">
        <?php echo $message; // Display feedback messages ?>

        <!-- Section: Add New User -->
        <fieldset class="admin-section chart-section">
            <legend><i class="fas fa-user-plus"></i> Add New User</legend>
            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="add-user-form">
                 <div class="form-row"> 
                    <div class="input-group"> <label for="new_username">Username:*</label> <input type="text" id="new_username" name="new_username" required> </div> 
                    <div class="input-group"> <label for="new_password">Password:*</label> <input type="password" id="new_password" name="new_password" required placeholder="Min 8 characters"> </div> 
                    <div class="input-group"> <label for="confirm_password">Confirm Password:*</label> <input type="password" id="confirm_password" name="confirm_password" required> </div> 
                </div>
                 <div class="form-row"> 
                    <div class="input-group"> <label for="first_name">First Name:*</label> <input type="text" id="first_name" name="first_name" required> </div> 
                    <div class="input-group"> <label for="last_name">Last Name:*</label> <input type="text" id="last_name" name="last_name" required> </div> 
                </div>
                 <div class="form-row"> 
                    <div class="input-group"> <label for="employee_id">Employee ID:*</label> <input type="text" id="employee_id" name="employee_id" required> </div> 
                    <div class="input-group"> <label for="department">Department:</label> <input type="text" id="department" name="department"> </div> 
                </div>
                 <div class="form-row"> 
                    <div class="input-group"> <label for="contact_number">Contact Number:</label> <input type="text" id="contact_number" name="contact_number"> </div> 
                    <div class="input-group"> <label for="email">Email:*</label> <input type="email" id="email" name="email" required> </div> 
                </div>
                 <div class="form-row"> 
                    <div class="input-group"> <label for="license_number">License Number:</label> <input type="text" id="license_number" name="license_number"> </div> 
                    <div class="input-group"> <label for="specialty">Specialty:</label> <input type="text" id="specialty" name="specialty"> </div> 
                </div>
                 <div class="form-row"> 
                    <div class="input-group"> <label for="new_role">Role:*</label> <select id="new_role" name="new_role" required> <option value="" disabled selected>-- Select --</option> <option value="nurse">Nurse</option> <option value="doctor">Doctor</option> <option value="admin">Admin</option> </select> </div> 
                    <div class="input-group checkbox-group"> <label for="is_active"> <input type="checkbox" id="is_active" name="is_active" value="1" checked> Active Account </label> </div> 
                </div>
                <button type="submit" name="add_user" class="btn">Create User</button>
            </form>
        </fieldset>

         <!-- Section: View Existing Users -->
        <fieldset class="admin-section chart-section">
             <legend><i class="fas fa-users"></i> Existing Users</legend>
             <?php if (!empty($users)): ?> 
                <div class="table-wrapper"> 
                    <table> 
                        <thead> <tr> <th>ID</th> <th>Username</th> <th>Full Name</th> <th>Role</th> <th>Emp ID</th> <th>Department</th> <th>Email</th> <th>Contact</th> <th>Status</th> <th>Actions</th> </tr> </thead> 
                        <tbody> 
                            <?php foreach ($users as $user): ?> 
                            <tr> 
                                <td data-label="ID"><?php echo htmlspecialchars($user['id']); ?></td> 
                                <td data-label="Username"><?php echo htmlspecialchars($user['username']); ?></td> 
                                <td data-label="Full Name"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></td> 
                                <td data-label="Role"><?php echo ucfirst(htmlspecialchars($user['role'])); ?></td> 
                                <td data-label="Emp ID"><?php echo htmlspecialchars($user['employee_id'] ?? 'N/A'); ?></td> 
                                <td data-label="Department"><?php echo htmlspecialchars($user['department'] ?? 'N/A'); ?></td> 
                                <td data-label="Email"><?php echo htmlspecialchars($user['email'] ?? 'N/A'); ?></td> 
                                <td data-label="Contact"><?php echo htmlspecialchars($user['contact_number'] ?? 'N/A'); ?></td> 
                                <td data-label="Status"><?php echo $user['is_active'] ? '<span class="status-active">Active</span>' : '<span class="status-inactive">Inactive</span>'; ?></td> 
                                <td data-label="Actions"> 
                                    <a href="edit_user.php?user_id=<?php echo $user['id']; ?>" class="btn btn-small btn-edit">Edit</a> 
                                    <?php if ($user['id'] != $admin_id): ?> 
                                        <?php if ($user['is_active']): ?> 
                                            <a href="admin_dashboard.php?action=deactivate&user_id=<?php echo $user['id']; ?>" class="btn btn-small btn-deactivate" onclick="return confirmStatusChange(<?php echo $user['id']; ?>, '<?php echo htmlspecialchars(addslashes($user['username']), ENT_QUOTES); ?>', 'deactivate');"> Deactivate </a> 
                                        <?php else: ?> 
                                            <a href="admin_dashboard.php?action=activate&user_id=<?php echo $user['id']; ?>" class="btn btn-small btn-activate" onclick="return confirmStatusChange(<?php echo $user['id']; ?>, '<?php echo htmlspecialchars(addslashes($user['username']), ENT_QUOTES); ?>', 'activate');"> Activate </a> 
                                        <?php endif; ?> 
                                        <!-- NEW: Delete User Button -->
                                        <a href="admin_dashboard.php?action=delete_user&user_id=<?php echo $user['id']; ?>" class="btn btn-small btn-delete" onclick="return confirmDeleteUser(<?php echo $user['id']; ?>, '<?php echo htmlspecialchars(addslashes($user['username']), ENT_QUOTES); ?>');">Delete</a>
                                    <?php else: ?> 
                                        <span class="action-text">(Self)</span> 
                                    <?php endif; ?> 
                                </td> 
                            </tr> 
                            <?php endforeach; ?> 
                        </tbody> 
                    </table> 
                </div> 
            <?php else: ?> <p>No users found.</p> <?php endif; ?>
        </fieldset>

        <hr class="divider">

        <!-- Section: Add New Patient -->
        <fieldset class="admin-section chart-section">
            <legend><i class="fas fa-user-plus"></i> Add New Patient</legend>
            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="add-patient-form">
                 <div class="input-group">
                    <label for="p_nfc_uid">NFC Tag UID (Optional, Unique):</label>
                    <input type="text" id="p_nfc_uid" name="p_nfc_uid" placeholder="e.g., PATIENT_JDOE_001">
                 </div>
                 <hr>
                <div class="form-row">
                    <div class="input-group"> <label for="p_first_name">First Name:*</label> <input type="text" id="p_first_name" name="p_first_name" required> </div>
                    <div class="input-group"> <label for="p_last_name">Last Name:*</label> <input type="text" id="p_last_name" name="p_last_name" required> </div>
                </div>
                 <div class="form-row"> 
                    <div class="input-group"> <label for="p_dob">Date of Birth:*</label> <input type="date" id="p_dob" name="p_dob" required> </div> 
                    <div class="input-group"> <label for="p_gender">Gender:*</label> 
                        <select id="p_gender" name="p_gender" required> 
                            <option value="">Select...</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                            <option value="Other">Other</option> 
                        </select> 
                    </div> 
                </div>
                 <div class="input-group"><label for="p_address">Address:</label><textarea id="p_address" name="p_address" rows="2"></textarea></div>
                 <div class="form-row"> 
                    <div class="input-group"><label for="p_phone">Phone Number:</label><input type="text" id="p_phone" name="p_phone"></div> 
                    <div class="input-group"><label for="p_emergency_name">Emergency Contact Name:</label><input type="text" id="p_emergency_name" name="p_emergency_name"></div> 
                </div>
                 <div class="input-group"><label for="p_emergency_phone">Emergency Contact Phone:</label><input type="text" id="p_emergency_phone" name="p_emergency_phone"></div><hr>
                 <div class="form-row"> 
                    <div class="input-group"><label for="p_date_admitted">Date Admitted:*</label><input type="datetime-local" id="p_date_admitted" name="p_date_admitted" value="<?php echo date('Y-m-d\TH:i'); ?>" required></div> 
                    <div class="input-group"><label for="p_assigned_doctor_id">Assign Doctor:</label>
                        <select id="p_assigned_doctor_id" name="p_assigned_doctor_id">
                            <option value="">-- Unassigned --</option>
                            <?php foreach ($doctors as $doctor): ?>
                                <option value="<?php echo $doctor['id']; ?>"><?php echo htmlspecialchars($doctor['last_name'] . ', ' . $doctor['first_name'] . ' (' . $doctor['username'] . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div> 
                </div>
                 <div class="input-group"><label for="p_diagnosis">Admitting Diagnosis:*</label><textarea id="p_diagnosis" name="p_diagnosis" rows="3" required></textarea></div>
                 <div class="input-group"><label for="p_allergies">Allergies:</label><textarea id="p_allergies" name="p_allergies" rows="2"></textarea></div>
                 <div class="input-group"><label for="p_history">Medical History:</label><textarea id="p_history" name="p_history" rows="3"></textarea></div>
                <button type="submit" name="add_patient" class="btn">Add Patient Record</button>
            </form>
        </fieldset>

         <!-- Section: View Existing Patients -->
        <fieldset class="admin-section chart-section">
             <legend><i class="fas fa-hospital-user"></i> Existing Patients</legend>
             <?php if (!empty($patients)): ?>
                <div class="table-wrapper">
                <table>
                     <thead><tr> <th>ID</th> <th>Name</th> <th>NFC UID</th> <th>Date Admitted</th> <th>Assigned Doctor</th> <th>Actions</th> </tr></thead>
                    <tbody>
                        <?php foreach ($patients as $pat): ?>
                            <tr>
                                <td data-label="ID"><?php echo htmlspecialchars($pat['id']); ?></td>
                                <td data-label="Name"><?php echo htmlspecialchars($pat['first_name'] . ' ' . $pat['last_name']); ?></td>
                                <td data-label="NFC UID"><?php echo htmlspecialchars($pat['nfc_uid'] ?? 'N/A'); ?></td>
                                <td data-label="Date Admitted"><?php echo htmlspecialchars($pat['date_admitted'] ? date('Y-m-d H:i', strtotime($pat['date_admitted'])) : 'N/A'); ?></td>
                                <td data-label="Assigned Doctor"><?php echo htmlspecialchars($pat['doctor_username'] ?? 'N/A'); ?></td>
                                 <td data-label="Actions"> 
                                    <a href="doctor_dashboard.php?search_query=<?php echo $pat['id']; ?>&search_patient" class="btn btn-small btn-view">View Chart</a>
                                    <!-- NEW: Edit Button -->
                                    <!-- We use urlencode(json_encode($pat)) to safely pass all patient data to the JS function -->
                                    <button type="button" class="btn btn-small btn-edit" onclick="openEditPatientModal('<?php echo urlencode(json_encode($pat)); ?>')">Edit</button>
                                    <!-- NEW: Delete Button -->
                                    <a href="admin_dashboard.php?action=delete_patient&patient_id=<?php echo $pat['id']; ?>" class="btn btn-small btn-delete" onclick="return confirmDeletePatient(<?php echo $pat['id']; ?>, '<?php echo htmlspecialchars(addslashes($pat['first_name'] . ' ' . $pat['last_name']), ENT_QUOTES); ?>');">Delete</a>
                                 </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php else: ?> <p>No patients found.</p> <?php endif; ?>
         </fieldset>

         <!-- Section: Basic Audit Log Report -->
         <fieldset class="admin-section chart-section">
             <legend><i class="fas fa-clipboard-list"></i> Recent Audit Log</legend>
             <?php if (isset($audit_error_message)) echo $audit_error_message; ?>
             <?php if (!empty($audit_logs)): ?>
                <div class="table-wrapper">
                <table>
                     <thead><tr><th>Timestamp</th><th>User</th><th>Action</th><th>Target</th><th>Details</th><th>IP</th></tr></thead>
                    <tbody>
                        <?php foreach ($audit_logs as $log): ?>
                            <tr>
                                <td data-label="Timestamp"><?php echo date('m-d-Y H:i:s', strtotime($log['timestamp'])); ?></td>
                                <td data-label="User"><?php echo htmlspecialchars($log['username'] ?? 'System'); ?></td>
                                <td data-label="Action"><?php echo htmlspecialchars($log['action_type']); ?></td>
                                <td data-label="Target"><?php echo htmlspecialchars(($log['target_type'] ?? '') . ($log['target_id'] ? ' (ID: ' . $log['target_id'] . ')' : '')); ?></td>
                                <td data-label="Details"><?php echo nl2br(htmlspecialchars($log['details'] ?? '-')); ?></td>
                                <td data-label="IP"><?php echo htmlspecialchars($log['ip_address'] ?? 'N/A'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
             <?php elseif (!isset($audit_error_message)): ?>
                 <p>No recent activity logged.</p>
             <?php endif; ?>
          </fieldset>

    </div> <!-- /.container -->

    <!-- =================================================================
    --- NEW: EDIT PATIENT MODAL ---
    ================================================================= -->
    <div id="editPatientModal" class="modal-backdrop">
        <div class="modal-content modal-lg">
            <div class="modal-header">
                <h2>Edit Patient Record</h2>
                <span class="modal-close" onclick="document.getElementById('editPatientModal').style.display='none'">&times;</span>
            </div>
            <div class="modal-body">
                <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="edit-patient-form">
                    <input type="hidden" id="edit_patient_id" name="edit_patient_id">
                    
                    <div class="input-group">
                        <label for="edit_p_nfc_uid">NFC Tag UID (Optional, Unique):</label>
                        <input type="text" id="edit_p_nfc_uid" name="p_nfc_uid" placeholder="e.g., PATIENT_JDOE_001">
                    </div>
                    <hr>
                    <div class="form-row">
                        <div class="input-group"> <label for="edit_p_first_name">First Name:*</label> <input type="text" id="edit_p_first_name" name="p_first_name" required> </div>
                        <div class="input-group"> <label for="edit_p_last_name">Last Name:*</label> <input type="text" id="edit_p_last_name" name="p_last_name" required> </div>
                    </div>
                    <div class="form-row"> 
                        <div class="input-group"> <label for="edit_p_dob">Date of Birth:*</label> <input type="date" id="edit_p_dob" name="p_dob" required> </div> 
                        <div class="input-group"> <label for="edit_p_gender">Gender:*</label> 
                            <select id="edit_p_gender" name="p_gender" required> 
                                <option value="">Select...</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option> 
                            </select> 
                        </div> 
                    </div>
                    <div class="input-group"><label for="edit_p_address">Address:</label><textarea id="edit_p_address" name="p_address" rows="2"></textarea></div>
                    <div class="form-row"> 
                        <div class="input-group"><label for="edit_p_phone">Phone Number:</label><input type="text" id="edit_p_phone" name="p_phone"></div> 
                        <div class="input-group"><label for="edit_p_emergency_name">Emergency Contact Name:</label><input type="text" id="edit_p_emergency_name" name="p_emergency_name"></div> 
                    </div>
                    <div class="input-group"><label for="edit_p_emergency_phone">Emergency Contact Phone:</label><input type="text" id="edit_p_emergency_phone" name="p_emergency_phone"></div><hr>
                    <div class="form-row"> 
                        <div class="input-group"><label for="edit_p_date_admitted">Date Admitted:*</label><input type="datetime-local" id="edit_p_date_admitted" name="p_date_admitted" required></div> 
                        <div class="input-group"><label for="edit_p_assigned_doctor_id">Assign Doctor:</label>
                            <select id="edit_p_assigned_doctor_id" name="p_assigned_doctor_id">
                                <option value="">-- Unassigned --</option>
                                <?php foreach ($doctors as $doctor): ?>
                                    <option value="<?php echo $doctor['id']; ?>"><?php echo htmlspecialchars($doctor['last_name'] . ', ' . $doctor['first_name'] . ' (' . $doctor['username'] . ')'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div> 
                    </div>
                    <div class="input-group"><label for="edit_p_diagnosis">Admitting Diagnosis:*</label><textarea id="edit_p_diagnosis" name="p_diagnosis" rows="3" required></textarea></div>
                    <div class="input-group"><label for="edit_p_allergies">Allergies:</label><textarea id="edit_p_allergies" name="p_allergies" rows="2"></textarea></div>
                    <div class="input-group"><label for="edit_p_history">Medical History:</label><textarea id="edit_p_history" name="p_history" rows="3"></textarea></div>
                    
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('editPatientModal').style.display='none'">Cancel</button>
                        <button type="submit" name="edit_patient" class="btn">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- =================================================================
    --- END OF EDIT PATIENT MODAL ---
    ================================================================= -->


     <footer>
        <p>&copy; <?php echo date("Y"); ?> RTECES </p>
    </footer>

</body>
</html>