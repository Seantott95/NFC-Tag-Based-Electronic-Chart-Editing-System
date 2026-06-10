<?php
date_default_timezone_set('Asia/Manila');

// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Check if user is logged in and is a nurse
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'nurse') {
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

$nurse_id = $_SESSION["user_id"];
$nurse_username = $_SESSION["username"];
$patient = null;
$prescriptions = [];
$medication_logs = [];
$vital_signs = [];
$progress_notes = [];
$iv_infusions = [];
$intake_output = [];
$lab_results = [];
$discharge_summary = null;
$message = '';
$search_query = ''; // Will hold name, ID, or NFC UID
$patient_id = null;
$load_by_nfc_uid = null; // Store NFC UID if provided from URL

// --- KEEP PATIENT LOADED AFTER FORM SAVES ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['search_query'])) {
    $search_query = trim($_POST['search_query']);
}

// --- 1. HANDLE CHIEF COMPLAINT & HISTORY UPDATE (STACKING) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_history'])) {
    $pid = $_POST['patient_id'];
    $sq = $_POST['search_query'] ?? $pid;
    
    // Grab what the nurse typed
    $new_complaint = trim($_POST['chief_complaint']);
    $new_illness = trim($_POST['past_medical_history']);
    
    // Create a timestamp so we know when it was added
    $timestamp = date('m-d-Y h:i A');

    // Only update Complaint if they actually typed something new
    if (!empty($new_complaint)) {
        $formatted_complaint = "[$timestamp] " . $new_complaint . "\n\n";
        // CONCAT glues the new text to the top of the old text!
        $sql1 = "UPDATE patients SET chief_complaint = CONCAT(?, IFNULL(chief_complaint, '')) WHERE id = ?";
        $stmt1 = $conn->prepare($sql1);
        $stmt1->bind_param("si", $formatted_complaint, $pid);
        $stmt1->execute();
        $stmt1->close();
    }

    // Only update Past Illness if they actually typed something new
    if (!empty($new_illness)) {
        $formatted_illness = "[$timestamp] " . $new_illness . "\n\n";
        $sql2 = "UPDATE patients SET past_medical_history = CONCAT(?, IFNULL(past_medical_history, '')) WHERE id = ?";
        $stmt2 = $conn->prepare($sql2);
        $stmt2->bind_param("si", $formatted_illness, $pid);
        $stmt2->execute();
        $stmt2->close();
    }

    // Refresh the page
    header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#clinical-history-wrapper");
    exit;
}


// --- HANDLE NEW VITAL SIGNS & FORCE HARD REFRESH ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_vitals'])) {
    $pid = $_POST['patient_id'] ?? '';
    $sq = $_POST['search_query'] ?? $pid; // Remember the patient
    
    // Get the form values
    $bp = $_POST['bp'] ?? '';
    $hr = $_POST['hr'] ?? null;
    $temp = $_POST['temp'] ?? '';
    $rr = $_POST['rr'] ?? null;
    $spo2 = $_POST['spo2'] ?? null;
    $pain = $_POST['pain'] ?? null;
    
    $sql = "INSERT INTO vital_signs (patient_id, blood_pressure, heart_rate, temperature, respiratory_rate, oxygen_saturation, pain_scale, recorded_by_user_id, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("issssssi", $pid, $bp, $hr, $temp, $rr, $spo2, $pain, $nurse_id);
        $stmt->execute();
        $stmt->close();
        
        // FORCES A HARD REFRESH: Instantly loads the new vitals!
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#vitals-wrapper" );
        exit;
    }
}


// --- 1. HANDLE ADDING NEW MEDICATION TO MAR (NURSE ONLY) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_mar_entry'])) {
    $pid = $_POST['patient_id'] ?? '';
    $sq = $_POST['search_query'] ?? $pid; 
    
    $med_name = $_POST['med_name'];
    $dosage = $_POST['dosage'];
    $route = $_POST['route'];
    $status = $_POST['status'];
    $notes = $_POST['notes'];
    
    $sql = "INSERT INTO medication_logs (patient_id, medication_name, dosage, route, status, notes, administered_by_nurse_id, date_administered) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("isssssi", $pid, $med_name, $dosage, $route, $status, $notes, $nurse_id);
        $stmt->execute();
        $stmt->close();
        
        // Force instant refresh
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#administered-mar-wrapper");
        exit;
    }
}

// --- 2. HANDLE UPDATING EXISTING MAR ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_mar'])) {
    $log_id = $_POST['log_id'];
    $status = $_POST['admin_status']; 
    $notes = $_POST['nurse_notes'];
    $sq = $_POST['search_query'] ?? ''; 
    
    $sql = "UPDATE medication_logs SET status=?, notes=?, administered_by_nurse_id=?, date_administered=NOW() WHERE id=?";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("ssii", $status, $notes, $nurse_id, $log_id);
        $stmt->execute();
        $stmt->close();
        
        // Force instant refresh
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#administered-mar-wrapper");
        exit;
    }
}



// --- HANDLE ADDING NEW NURSE NOTE & FORCE HARD REFRESH ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_nurse_note'])) {
    $pid = $_POST['patient_id'] ?? '';
    $sq = $_POST['search_query'] ?? $pid; 
    
    $note_text = trim($_POST['note_text']);
    $note_type = 'Nurse Note'; // Set the type automatically
    
    $sql = "INSERT INTO progress_notes (patient_id, note_type, note_text, created_by_user_id, created_at) VALUES (?, ?, ?, ?, NOW())";
    
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("issi", $pid, $note_type, $note_text, $nurse_id);
        $stmt->execute();
        $stmt->close();
        
        // FORCES A HARD REFRESH: Instantly loads the new note!
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#notes-wrapper");
        exit;
    }
}


// --- HANDLE STARTING NEW IV & FORCE HARD REFRESH ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['start_iv'])) {
    $pid = $_POST['patient_id'] ?? '';
    $sq = $_POST['search_query'] ?? $pid; 
    
    $fluid = $_POST['iv_fluid_type'];
    $rate = $_POST['iv_rate'];
    $site = $_POST['iv_site'];
    
    $sql = "INSERT INTO iv_infusions (patient_id, fluid_name, rate, site, started_by_user_id, start_time) VALUES (?, ?, ?, ?, ?, NOW())";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("isssi", $pid, $fluid, $rate, $site, $nurse_id);
        $stmt->execute();
        $stmt->close();
        
        // Notice the #iv-wrapper at the end! This keeps the page scrolled down.
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#iv-wrapper");
        exit;
    }
}

// --- HANDLE STOPPING IV & FORCE HARD REFRESH ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['stop_iv'])) {
    $iv_id = $_POST['iv_infusion_id'];
    $sq = $_POST['search_query'] ?? ''; 
    
    $sql = "UPDATE iv_infusions SET stop_time = NOW(), stopped_by_user_id = ? WHERE id = ?";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("ii", $nurse_id, $iv_id);
        $stmt->execute();
        $stmt->close();
        
        // Notice the #iv-wrapper at the end!
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#iv-wrapper");
        exit;
    }
}


// --- HANDLE ADDING I&O & FORCE HARD REFRESH ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_io'])) {
    $pid = $_POST['patient_id'] ?? '';
    $sq = $_POST['search_query'] ?? $pid; 
    
    $shift_date = $_POST['shift_date'];
    $exact_time = $_POST['exact_time']; // <-- Captures the exact time you typed
    $shift_time = $_POST['shift_time'];
    $entry_type = $_POST['entry_type'];
    $source_description = $_POST['source_description'];
    $volume_ml = $_POST['volume_ml'];
    $nurse_id = $_SESSION['user_id'];
    
    // Combine the Date and Time into one strict timestamp for the database
    $recorded_at = $shift_date . ' ' . $exact_time . ':00';
    
    // Notice we removed NOW() and put a ? at the end for our custom time
    $sql = "INSERT INTO intake_output (patient_id, shift_date, shift_time, entry_type, source_description, volume_ml, recorded_by_user_id, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
    
    if ($stmt = $conn->prepare($sql)) {
        // "isssssis" means: integer, string, string, string, string, string, integer, string
        $stmt->bind_param("isssssis", $pid, $shift_date, $shift_time, $entry_type, $source_description, $volume_ml, $nurse_id, $recorded_at);
        $stmt->execute();
        $stmt->close();
        
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#io-wrapper");
        exit;
    }
}



// --- 2. HANDLE MAR (MEDICATION ADMINISTRATION) UPDATE ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_mar'])) {
    $log_id = $_POST['log_id'];
    $status = $_POST['admin_status']; 
    $notes = $_POST['nurse_notes'];
    // Update the medication_logs table (make sure you added a 'status' column to this table in your DB!)
    $sql = "UPDATE medication_logs SET status=?, notes=?, administered_by_nurse_id=?, date_administered=NOW() WHERE id=?";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("ssii", $status, $notes, $nurse_id, $log_id);
        if ($stmt->execute()) { $message = "<div class='message success'>MAR updated successfully!</div>"; }
        $stmt->close();
    }
}

// --- 3. HANDLE NEW LAB RESULTS (Updated for Auto-Refresh) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_lab_result'])) {
    $pid = $_POST['patient_id'] ?? '';
    $sq = $_POST['search_query'] ?? $pid; 
    
    $test_name = $_POST['lab_test_name'];
    $result_val = $_POST['lab_result_value'];
    $date = date('Y-m-d H:i:s');
    $status = 'Final';
    
    $sql = "INSERT INTO lab_results (patient_id, test_name, result_value, result_datetime, status) VALUES (?, ?, ?, ?, ?)";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("issss", $pid, $test_name, $result_val, $date, $status);
        $stmt->execute();
        $stmt->close();
        
        // This forces the refresh and snaps right back to the Lab section!
        header("Location: nurse_dashboard.php?search_patient=true&search_query=" . urlencode($sq) . "#lab-wrapper");
        exit;
    }
}

// --- Check for NFC UID from URL (passed from login) ---
if (isset($_GET['nfc_uid'])) {
    $load_by_nfc_uid = filter_var(trim($_GET['nfc_uid']), FILTER_SANITIZE_STRING, FILTER_FLAG_NO_ENCODE_QUOTES);
    if (!empty($load_by_nfc_uid)) {
        $search_query = $load_by_nfc_uid; // Use NFC UID as the search query
         $message = "<div class='message info'>Loading patient chart via NFC Tag ID: " . htmlspecialchars($load_by_nfc_uid) . "</div>";
    }
}
// --- Handle Patient Search Form ---
elseif ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['search_patient'])) {
    $search_query = trim($_GET['search_query'] ?? '');
    $load_by_nfc_uid = null; // Clear NFC load flag if doing a manual search
}

// --- Fetch Patient Data if Search Query Exists ---
if (!empty($search_query)) {
    $stmt_patient = null;
    $sql_patient = "";

     try {
        // Determine search type
        if ($load_by_nfc_uid !== null) {
            // Search by NFC UID (exact match)
            $sql_patient = "SELECT p.*, u.username as doctor_username, u.first_name as doc_fname, u.last_name as doc_lname
                            FROM patients p
                            LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor'
                            WHERE p.nfc_uid = ?";
            $stmt_patient = $conn->prepare($sql_patient);
            if (!$stmt_patient) throw new Exception("Prepare failed (Patient NFC Search): " . $conn->error);
            $stmt_patient->bind_param("s", $load_by_nfc_uid);

        } elseif (ctype_digit($search_query)) {
            // Search by exact Patient ID (numeric)
            $sql_patient = "SELECT p.*, u.username as doctor_username, u.first_name as doc_fname, u.last_name as doc_lname
                            FROM patients p
                            LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor'
                            WHERE p.id = ?";
            $stmt_patient = $conn->prepare($sql_patient);
            if (!$stmt_patient) throw new Exception("Prepare failed (Patient ID Search): " . $conn->error);
            $patient_id_search = intval($search_query);
            $stmt_patient->bind_param("i", $patient_id_search);

        } else {
            // Search by first name or last name using LIKE
            $sql_patient = "SELECT p.*, u.username as doctor_username, u.first_name as doc_fname, u.last_name as doc_lname
                            FROM patients p
                            LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor'
                            WHERE p.first_name LIKE ? OR p.last_name LIKE ?";
            $stmt_patient = $conn->prepare($sql_patient);
             if (!$stmt_patient) throw new Exception("Prepare failed (Patient Name Search): " . $conn->error);
            $search_term = "%" . $search_query . "%";
            $stmt_patient->bind_param("ss", $search_term, $search_term);
        }

        // Execute patient search
        if (!$stmt_patient->execute()) { throw new Exception("Execute failed (Patient Search): " . $stmt_patient->error); }
        $result_patient = $stmt_patient->get_result();

        if ($result_patient->num_rows > 0) {
            $patient = $result_patient->fetch_assoc();
            $patient_id = $patient['id']; // Get the actual patient ID

            // --- Fetch Related Data only if patient found ---
            if ($patient_id) {
                log_audit($conn, $nurse_id, $nurse_username, 'VIEW_PATIENT_CHART', 'Patient', $patient_id, "Nurse viewed chart for patient {$patient['first_name']} {$patient['last_name']}");
                
                // Fetch Pending Prescriptions
                $sql_presc = "SELECT pr.*, u.username as prescriber_username, u.first_name as doc_fname, u.last_name as doc_lname
                                FROM prescriptions pr
                                JOIN users u ON pr.prescribed_by_doctor_id = u.id
                                WHERE pr.patient_id = ? AND pr.status = 'pending' ORDER BY pr.date_prescribed DESC";
                $stmt_presc = $conn->prepare($sql_presc);
                if ($stmt_presc) {
                    $stmt_presc->bind_param("i", $patient_id);
                    if ($stmt_presc->execute()) {
                        $result_presc = $stmt_presc->get_result();
                        while ($row = $result_presc->fetch_assoc()) { $prescriptions[] = $row; }
                    }
                    $stmt_presc->close();
                }

                



                // Fetch Medication Logs (MAR)
                $sql_logs = "SELECT ml.*, u.username as nurse_username, u.first_name as nurse_fname, u.last_name as nurse_lname
                               FROM medication_logs ml
                               JOIN users u ON ml.administered_by_nurse_id = u.id
                               WHERE ml.patient_id = ? ORDER BY ml.date_administered DESC LIMIT 20";
                $stmt_logs = $conn->prepare($sql_logs);
                if($stmt_logs) {
                    $stmt_logs->bind_param("i", $patient_id);
                    if($stmt_logs->execute()) {
                        $result_logs = $stmt_logs->get_result();
                        while ($row = $result_logs->fetch_assoc()) { $medication_logs[] = $row; }
                    }
                    $stmt_logs->close();
                }

                 // Fetch Vital Signs
                $sql_vitals = "SELECT vs.*, u.username as recorder_username, u.first_name as rec_fname, u.last_name as rec_lname
                                FROM vital_signs vs
                                JOIN users u ON vs.recorded_by_user_id = u.id
                                WHERE vs.patient_id = ? ORDER BY vs.recorded_at DESC LIMIT 10";
                $stmt_vitals = $conn->prepare($sql_vitals);
                 if($stmt_vitals) {
                    $stmt_vitals->bind_param("i", $patient_id);
                    if($stmt_vitals->execute()) {
                        $result_vitals = $stmt_vitals->get_result();
                        while ($row = $result_vitals->fetch_assoc()) { $vital_signs[] = $row; }
                    }
                    $stmt_vitals->close();
                }

                 // Fetch Progress Notes
                $sql_notes = "SELECT pn.*, u.username as author_username, u.role as author_role, u.first_name as author_fname, u.last_name as author_lname
                                FROM progress_notes pn
                                JOIN users u ON pn.created_by_user_id = u.id
                                WHERE pn.patient_id = ? ORDER BY pn.created_at DESC LIMIT 15";
                $stmt_notes = $conn->prepare($sql_notes);
                 if($stmt_notes) {
                    $stmt_notes->bind_param("i", $patient_id);
                    if($stmt_notes->execute()) {
                        $result_notes = $stmt_notes->get_result();
                        while ($row = $result_notes->fetch_assoc()) { $progress_notes[] = $row; }
                    }
                    $stmt_notes->close();
                }

                // Fetch IV Infusions
                $sql_iv = "SELECT iv.*, u_start.username as starter_username, u_stop.username as stopper_username,
                                  iv.fluid_name, iv.rate, iv.site 
                              FROM iv_infusions iv
                              JOIN users u_start ON iv.started_by_user_id = u_start.id
                              LEFT JOIN users u_stop ON iv.stopped_by_user_id = u_stop.id
                              WHERE iv.patient_id = ? ORDER BY iv.start_time DESC LIMIT 10";
                $stmt_iv = $conn->prepare($sql_iv);
                 if($stmt_iv) {
                    $stmt_iv->bind_param("i", $patient_id);
                    if($stmt_iv->execute()) {
                        $result_iv = $stmt_iv->get_result();
                        while ($row = $result_iv->fetch_assoc()) { $iv_infusions[] = $row; }
                    }
                    $stmt_iv->close();
                }



                // Fetch Intake/Output (FIXED SORTING)
                $sql_io = "SELECT io.*, u.username as recorder_username 
                              FROM intake_output io
                              JOIN users u ON io.recorded_by_user_id = u.id
                              WHERE io.patient_id = ? ORDER BY io.recorded_at DESC LIMIT 20";
                $stmt_io = $conn->prepare($sql_io);
                 if($stmt_io) {
                    $stmt_io->bind_param("i", $patient_id);
                    if($stmt_io->execute()) {
                        $result_io = $stmt_io->get_result();
                        while ($row = $result_io->fetch_assoc()) { $intake_output[] = $row; }
                    }
                    $stmt_io->close();
                }




                // Fetch Lab Results
                $sql_labs = "SELECT * FROM lab_results WHERE patient_id = ? ORDER BY result_datetime DESC, collection_datetime DESC LIMIT 15";
                $stmt_labs = $conn->prepare($sql_labs);
                 if($stmt_labs) {
                    $stmt_labs->bind_param("i", $patient_id);
                    if($stmt_labs->execute()) {
                        $result_labs = $stmt_labs->get_result();
                        while ($row = $result_labs->fetch_assoc()) { $lab_results[] = $row; }
                    }
                    $stmt_labs->close();
                }

            }

        } else {
            // No patient found
            $message .= "<div class='message error'>No patient found. Please check the ID or tag.</div>";
        }
        $stmt_patient->close();

    } catch (Exception $e) {
        $message .= "<div class='message error'>An error occurred: " . htmlspecialchars($e->getMessage()) . "</div>";
        error_log("Nurse Dashboard Error: " . $e->getMessage());
        if (isset($stmt_patient) && $stmt_patient instanceof mysqli_stmt && isset($stmt_patient->sqlstate)) { $stmt_patient->close(); }
    }
}

// Close connection
if (isset($conn) && $conn instanceof mysqli && $conn->thread_id) {
    closeDbConnection($conn);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nurse Dashboard - RTECES</title>
    <link rel="stylesheet" href="style.css">
     <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
     <style>
        /* --- Styles for AJAX Toast Message --- */
        #toast-container {
            position: fixed;
            top: 80px; 
            right: 20px;
            z-index: 1050;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .toast {
            min-width: 250px;
            max-width: 350px;
            background-color: #333;
            color: #fff;
            padding: 15px 20px;
            border-radius: 8px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
            opacity: 0;
            transform: translateX(100%);
            transition: all 0.5s cubic-bezier(0.68, -0.55, 0.27, 1.55);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .toast.show { opacity: 1; transform: translateX(0); }
        .toast.hide { opacity: 0; transform: translateX(100%); }
        .toast.success { background-color: #28a745; }
        .toast.error { background-color: #dc3545; }
        .toast.info { background-color: #17a2b8; }
        .toast i { font-size: 20px; }

        /* --- Responsive Header Fixes --- */
        body { margin: 0; padding: 0; }
        .main-header {
            width: 100%;
            margin-left: 0;
            margin-right: 0;
            padding: 10px 20px;
            box-sizing: border-box;
        }
        .header-content {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            max-width: 100%;
        }
        .header-title { margin: 0; font-size: 1.5em; }
        .user-info {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-left: auto;
        }
        .user-info span, .user-info a:not(.btn-logout) {
            white-space: nowrap;
            font-size: 0.9em;
        }
        .user-info .btn-logout { font-size: 0.8em; padding: 6px 12px; }
        .dashboard-subtitle {
             width: 100%;
             box-sizing: border-box;
             font-size: 1.1em;
             margin-top: 5px;
        }

        /* LIVE CLOCK STYLE */
        #live-clock {
            font-family: 'Courier New', Courier, monospace;
            font-weight: bold;
            color: #fff;
            background: rgba(255,255,255,0.2);
            padding: 5px 10px;
            border-radius: 4px;
            font-size: 1.1em;
            margin-right: 15px;
        }

        @media (max-width: 768px) {
            .header-content { align-items: center; }
            .header-title { font-size: 1.3em; }
            .user-info { justify-content: flex-end; gap: 8px; }
             .user-info span, .user-info a:not(.btn-logout) { font-size: 0.8em; }
             .user-info .btn-logout { font-size: 0.7em; padding: 5px 10px; }
            .dashboard-subtitle { font-size: 1em; text-align: left; padding-top: 8px; }
            .container { padding: 10px; }
            #live-clock { font-size: 0.9em; margin-right: 5px; }
        }
        @media (max-width: 480px) {
            .header-title { font-size: 1.2em; }
            .user-info { gap: 5px; }
             .user-info span, .user-info a:not(.btn-logout) { font-size: 0.7em; }
        }

        /* --- Print Modal Styles --- */
        .modal-backdrop {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background-color: rgba(0,0,0,0.5);
            z-index: 1040;
            justify-content: center;
            align-items: center;
        }
        .modal-content {
            background-color: #fff;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.3);
            width: 90%;
            max-width: 500px;
            z-index: 1041;
        }
        .modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #eee;
            padding-bottom: 10px;
            margin-bottom: 15px;
        }
        .modal-header h3 { margin: 0; }
        .modal-close {
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
        }
        .modal-body {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .modal-body label {
            display: block;
            padding: 5px;
            border-radius: 4px;
        }
        .modal-body label:hover { background-color: #f4f4f4; }
        .modal-footer {
            border-top: 1px solid #eee;
            padding-top: 15px;
            margin-top: 15px;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        
        /* --- Print-Specific Styles (CORRECTED) --- */
        .no-print { }

        @media print {
            /* Hide elements we NEVER want to print */
            .no-print,
            .main-header,
            #toast-container,
            .chart-header-controls,
            .patient-chart > h2.no-print,
            .patient-chart > p.no-print,
            .patient-chart > hr.divider, /* Hide all dividers */
            .ajax-form,
            form, /* Hide all forms */
            .btn,
            .btn-small,
            [data-label="Action"],
            .small-label,
            .small-textarea,
            .modal-backdrop,
            .nfc-prompt-container { /* Hide the NFC prompt when printing */
                display: none !important;
            }

            /* By default, hide all chart sections */
            .chart-section {
                display: none !important;
            }
            
            /* ONLY show the title and the sections that *are* selected */
            .printable-section-title-show, /* Use the JS toggle class */
            .printable-section {
                display: block !important;
            }
            
            /* Make sure all children of the printable section are visible */
            .printable-section * {
                visibility: visible !important;
            }
            
            /* Reset body for printing */
            body { margin: 0; padding: 0; }

            /* Add a page break after each section */
            .printable-section { page-break-after: always; }
            fieldset.printable-section { page-break-inside: avoid; }
            
            /* Ensure table rows are displayed correctly */
            table, thead, tbody, tr {
                display: table !important; /* Use table display properties */
                width: 100% !important;
                border-collapse: collapse;
            }
            tr { page-break-inside: avoid; }
            th, td {
                display: table-cell !important;
                border: 1px solid #ccc;
                padding: 5px;
            }
            /* Hide mobile labels */
            td::before { display: none !important; }
            
            /* Ensure the legend of the printed section is visible */
            .printable-section > legend {
                display: block !important;
                font-size: 1.2em;
                font-weight: bold;
                margin-bottom: 10px;
            }

            /* Hide the patient title by default */
            .printable-section-title { display: none !important; }
        }
        
        /* New NFC Prompt Styles */
        .nfc-prompt-container {
            text-align: center;
            padding: 50px 20px;
            background-color: #ffffff;
            border-radius: 12px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.05);
            margin-bottom: 30px;
            border: 2px dashed #e9ecef;
        }
        .nfc-icon-circle {
            width: 100px;
            height: 100px;
            background-color: #eef2f7;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
        }
        .nfc-icon-circle i {
            font-size: 3rem;
            color: #4a7ff4;
        }
        .nfc-prompt-container h2 {
            margin: 0 0 10px;
            color: #343a40;
            font-size: 1.8rem;
        }
        .nfc-prompt-container p {
            color: #6c757d;
            font-size: 1.1rem;
            margin: 0;
        }




        /* Layout */
.layout-wrapper {
    display: flex;
    min-height: 100vh;
    background: #f4f6f9;
}

/* Sidebar */
.sidebar {
    width: 250px;
    background: #1e293b;
    color: #fff;
    position: fixed;
    height: 100%;
    left: 0;
    top: 0;
    padding: 20px;
    transition: transform 0.3s ease;
    z-index: 1000;
}

/* Hidden by default on mobile */
.sidebar.closed {
    transform: translateX(-100%);
}

.sidebar-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.sidebar-nav a {
    display: block;
    color: #cbd5e1;
    text-decoration: none;
    margin-top: 15px;
    padding: 10px;
    border-radius: 6px;
    transition: 0.3s;
}

.sidebar-nav a:hover,
.sidebar-nav a.active {
    background: #334155;
    color: #fff;
}

/* Main Content */
.main-content {
    flex: 1;
    margin-left: 250px;
    display: flex;
    flex-direction: column;
    transition: margin-left 0.3s ease;
}

.main-content.full {
    margin-left: 0;
}

/* Topbar */
.topbar {
    background: #ffffff;
    padding: 15px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    border-bottom: 1px solid #e5e7eb;
}

.hamburger-btn {
    background: none;
    border: none;
    font-size: 20px;
    cursor: pointer;
    margin-right: 10px;
}

.sidebar-close-btn {
    background: none;
    border: none;
    color: #fff;
    font-size: 18px;
    cursor: pointer;
}

/* Content */
.content-area {
    padding: 20px;
}

/* MOBILE */
@media (max-width: 768px) {
    .sidebar {
        transform: translateX(-100%);
    }

    .sidebar.open {
        transform: translateX(0);
    }

    .main-content {
        margin-left: 0;
    }
}






/* =========================================================
   THE FINAL PERFECT PORTRAIT PRINT CSS
   ========================================================= */
@media print {
    /* 1. HIDE URLS AND DATES: @page margin MUST be 0! */
    @page {
        size: portrait;
        margin: 0 !important; 
    }

    /* 2. ADD SAFE MARGIN TO BODY: So the table doesn't touch the physical paper edge */
    body {
        margin: 1cm !important;
        padding: 0 !important;
        -webkit-print-color-adjust: exact;
    }

    /* 3. FIX CONTAINERS: Stop the website layout from squishing the table */
    .main-content, .card, .card-body, .table-responsive, .container-fluid {
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        overflow: visible !important;
        display: block !important;
    }

    /* 4. THE TABLE GRID FIX: Force headers and rows to lock together! */
    table, .table {
        display: table !important; /* This is the magic word that fixes alignment */
        width: 100% !important;
        max-width: 100% !important;
        table-layout: fixed !important; 
        border-collapse: collapse !important;
    }

    /* Ensure Bootstrap doesn't break table rows across pages */
    thead { display: table-header-group !important; }
    tbody { display: table-row-group !important; }
    tr { 
        display: table-row !important; 
        page-break-inside: avoid !important; 
    }

    /* 5. PERFECT CELLS: Clean borders and text wrapping */
    th, td {
        display: table-cell !important;
        border: 1px solid #000 !important; /* Dark solid borders for medical charts */
        padding: 6px !important;
        font-size: 11px !important;
        text-align: left !important;
        vertical-align: top !important;
        white-space: normal !important;
        word-wrap: break-word !important;
    }

    /* ====================================================================
       6. STRICT COLUMN WIDTHS (SCOPED TO SPECIFIC TABLES SO THEY DON'T BREAK)
       ==================================================================== */
    
    /* A. Intake & Output Table (5 Columns) */
    #io-wrapper table th:nth-child(1), #io-wrapper table td:nth-child(1) { width: 18% !important; } 
    #io-wrapper table th:nth-child(2), #io-wrapper table td:nth-child(2) { width: 20% !important; } 
    #io-wrapper table th:nth-child(3), #io-wrapper table td:nth-child(3) { width: 22% !important; } 
    #io-wrapper table th:nth-child(4), #io-wrapper table td:nth-child(4) { width: 22% !important; } 
    #io-wrapper table th:nth-child(5), #io-wrapper table td:nth-child(5) { width: 18% !important; } 

    /* B. Vital Signs Table (8 Columns) - Perfectly balanced for Portrait! */
    #vitals-wrapper table th:nth-child(1), #vitals-wrapper table td:nth-child(1) { width: 16% !important; } /* Timestamp */
    #vitals-wrapper table th:nth-child(2), #vitals-wrapper table td:nth-child(2) { width: 14% !important; } /* BP */
    #vitals-wrapper table th:nth-child(3), #vitals-wrapper table td:nth-child(3) { width: 10% !important; } /* HR */
    #vitals-wrapper table th:nth-child(4), #vitals-wrapper table td:nth-child(4) { width: 10% !important; } /* Temp */
    #vitals-wrapper table th:nth-child(5), #vitals-wrapper table td:nth-child(5) { width: 10% !important; } /* RR */
    #vitals-wrapper table th:nth-child(6), #vitals-wrapper table td:nth-child(6) { width: 10% !important; } /* SpO2 */
    #vitals-wrapper table th:nth-child(7), #vitals-wrapper table td:nth-child(7) { width: 10% !important; } /* Pain */
    #vitals-wrapper table th:nth-child(8), #vitals-wrapper table td:nth-child(8) { width: 20% !important; } /* Recorded By */

    /* 7. HIDE JUNK: Buttons and sidebars */
    #sidebar, .action-buttons, button, input[type="submit"], .navbar {
        display: none !important;
    }
}

    </style>
</head>
<body>

<div class="layout-wrapper">

    <!-- SIDEBAR -->
    <aside class="sidebar no-print" id="sidebar">
        <div class="sidebar-header">
            <h2>RTECES</h2>
            <button id="closeSidebar" class="sidebar-close-btn">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <nav class="sidebar-nav">
            <a href="nurse_dashboard.php" class="active">
                <i class="fas fa-columns"></i> Clinical Dashboard
            </a>

            <a href="profile.php">
                <i class="fas fa-user"></i> My Profile
            </a>

            <a href="logout.php">
                <i class="fas fa-sign-out-alt"></i> Logout
            </a>
        </nav>
    </aside>

    <!-- MAIN CONTENT -->
    <div class="main-content">

        <!-- TOPBAR -->
        <header class="topbar no-print">

            <!-- Hamburger Button -->
            <button id="openSidebar" class="hamburger-btn">
                <i class="fas fa-bars"></i>
            </button>

            <h1>Nurse Dashboard</h1>

            <div class="topbar-right">
                <div id="live-clock"></div>
                <span>Welcome, <?php echo htmlspecialchars($nurse_username); ?> (Nurse)</span>
            </div>

        </header>

        <div class="content-area">
            <div class="container">



    <div class="container">
        <!-- Re-added Search Bar -->
        <div class="search-container no-print">
            <h3><i class="fas fa-search"></i> Search Patient</h3>
            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="GET">
                <input type="text" name="search_query" placeholder="Enter Patient Name or ID" value="<?php echo htmlspecialchars($search_query); ?>" required>
                <button type="submit" name="search_patient" class="btn">Search</button>
            </form>
        </div>
        
        <div class="no-print"><?php echo $message; // Display feedback messages ?></div>
        <div id="toast-container" class="no-print"></div> <!-- For AJAX responses -->

        <?php if ($patient): ?>
            <!-- This h2 will be shown when printing any section -->
            <h2 class="printable-section-title" style="display: none;">
                Patient Chart: <?php echo htmlspecialchars($patient['first_name']) . ' ' . htmlspecialchars($patient['last_name']); ?>
                (ID: <?php echo $patient['id']; ?>)
            </h2>

            <!-- NEW: Main Print Button -->
            <div class="chart-header-controls no-print" style="text-align: right; margin-bottom: 15px;">
                <button id="open-print-modal-btn" class="btn btn-primary"><i class="fas fa-print"></i> Print Chart</button>
            </div>

            <div class="patient-chart">
                <h2 class="no-print">
                    Patient Chart: <?php echo htmlspecialchars($patient['first_name']) . ' ' . htmlspecialchars($patient['last_name']); ?>
                    <span class="patient-id">(ID: <?php echo $patient['id']; ?>)</span>
                </h2>
                <?php if ($patient['nfc_uid']): ?>
                    <p class="no-print" style="font-style: italic; color: #555; margin-top: -10px; margin-bottom: 10px;">
                        <i class="fas fa-wifi" style="color: #007bff; margin-right: 5px;"></i>NFC Tag ID: <?php echo htmlspecialchars($patient['nfc_uid']); ?>
                    </p>
                <?php endif; ?>
                <hr class="divider no-print">

                <!-- Section: Patient Demographics -->
                <fieldset class="chart-section no-print" id="demographics-wrapper"> <!-- Added ID for print selection -->
                    <legend><i class="fas fa-address-card"></i> Demographics & Admission</legend>
                    <p><strong>Date of Birth:</strong> <?php echo htmlspecialchars($patient['date_of_birth'] ?? 'N/A'); ?></p>
                    <p><strong>Gender:</strong> <?php echo htmlspecialchars($patient['gender'] ?? 'N/A'); ?></p>
                    <p><strong>Address:</strong> <?php echo htmlspecialchars($patient['address'] ?? 'N/A'); ?></p>
                    <p><strong>Phone:</strong> <?php echo htmlspecialchars($patient['phone_number'] ?? 'N/A'); ?></p>
                    <p><strong>Emergency Contact:</strong> <?php echo htmlspecialchars($patient['emergency_contact_name'] ?? 'N/A'); ?> (<?php echo htmlspecialchars($patient['emergency_contact_phone'] ?? 'N/A'); ?>)</p>
                    <hr>
                    <p><strong>Date Admitted:</strong> <?php echo htmlspecialchars($patient['date_admitted'] ? date('Y-m-d H:i', strtotime($patient['date_admitted'])) : 'N/A'); ?></p>
                    <p><strong>Admitting Diagnosis:</strong> <?php echo nl2br(htmlspecialchars($patient['admitting_diagnosis'] ?? 'N/A')); ?></p>
                    <p><strong>Assigned Doctor:</strong> <?php echo htmlspecialchars(($patient['doc_fname'] ?? '') . ' ' . ($patient['doc_lname'] ?? '(Unassigned)')); ?></p>
                    <p><strong>Allergies:</strong> <span style="color: red; font-weight: bold;"><?php echo nl2br(htmlspecialchars($patient['allergies'] ?? 'N/A')); ?></span></p>
                    <p><strong>Medical History:</strong> <?php echo nl2br(htmlspecialchars($patient['medical_history'] ?? 'N/A')); ?></p>
                </fieldset>


                <fieldset class="chart-section" id="clinical-history-wrapper">
    <legend><i class="fas fa-file-medical"></i> Clinical History</legend>
    
    <form method="POST" class="no-print" style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 15px; border: 1px solid #ddd;">
        <h3 style="margin-top: 0; font-size: 16px; margin-bottom: 15px;">Update History</h3>
        <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
        
        <div class="input-group" style="margin-bottom: 15px;">
            <label for="chief_complaint">Chief Complaint:</label>
            <textarea id="chief_complaint" name="chief_complaint" rows="2" placeholder="Enter new chief complaint..." style="width: 100%; padding: 8px;"></textarea>
        </div>
        
        <div class="input-group" style="margin-bottom: 15px;">
            <label for="past_medical_history">History of Past Illness:</label>
            <textarea id="past_medical_history" name="past_medical_history" rows="2" placeholder="Enter history..." style="width: 100%; padding: 8px;"></textarea>
        </div>
        
        <button type="submit" name="update_history" class="btn btn-primary" style="background: #007bff; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer;">
            <i class="fas fa-save"></i> Save History
        </button>
    </form>
    
    <div id="clinical-history-list">
    <h3 style="font-size: 16px; margin-bottom: 10px;">Current Patient History</h3>
    
    <div style="display: flex; gap: 20px;">
        <div style="flex: 1; background: #fff; padding: 15px; border: 1px solid #ddd; border-radius: 5px;">
            <h4 style="margin-top: 0;">Chief Complaint</h4>
            <div style="white-space: pre-wrap; word-wrap: break-word; max-height: 250px; overflow-y: auto; color: #333; line-height: 1.5;">
                <?php echo !empty($patient['chief_complaint']) ? htmlspecialchars($patient['chief_complaint']) : "No chief complaints recorded."; ?>
            </div>
        </div>

        <div style="flex: 1; background: #fff; padding: 15px; border: 1px solid #ddd; border-radius: 5px;">
            <h4 style="margin-top: 0;">History of Past Illness</h4>
            <div style="white-space: pre-wrap; word-wrap: break-word; max-height: 250px; overflow-y: auto; color: #333; line-height: 1.5;">
                <?php echo !empty($patient['past_medical_history']) ? htmlspecialchars($patient['past_medical_history']) : "No past illnesses recorded."; ?>
            </div>
        </div>
    </div>
</div>
    
    <div class="print-only" style="display: none;">
        <p><strong>Chief Complaint:</strong> <br><?php echo nl2br(htmlspecialchars($patient['chief_complaint'] ?? 'None recorded')); ?></p>
        <p><strong>History of Past Illness:</strong> <br><?php echo nl2br(htmlspecialchars($patient['past_medical_history'] ?? 'None recorded')); ?></p>
    </div>
</fieldset>

                <!-- Section: Vital Signs -->
                <fieldset class="chart-section" id="vitals-wrapper">
                    <legend><i class="fas fa-heartbeat"></i> Vital Signs</legend>
                         <!-- Form to Add New Vitals -->
                    <form method="POST" class="no-print" id="form-vitals">
    <h3>Record New Vitals</h3>
    
    <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
    <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
    
    <div class="form-row">
        <div class="input-group"><label for="bp">Blood Pressure (BP):</label><input type="text" id="bp" name="bp" placeholder="e.g., 120/80"></div>
        <div class="input-group"><label for="hr">Heart Rate (HR):</label><input type="number" id="hr" name="hr" placeholder="bpm"></div>
        <div class="input-group"><label for="temp">Temperature (°C):</label><input type="text" id="temp" name="temp" placeholder="e.g., 36.8"></div>
    </div>
    <div class="form-row">
        <div class="input-group"><label for="rr">Resp. Rate (RR):</label><input type="number" id="rr" name="rr" placeholder="breaths/min"></div>
        <div class="input-group"><label for="spo2">Oxygen Sat. (SpO2):</label><input type="number" id="spo2" name="spo2" placeholder="%"></div>
        <div class="input-group"><label for="pain">Pain Scale (0-10):</label><input type="number" id="pain" name="pain" min="0" max="10"></div>
    </div>
    <button type="submit" name="add_vitals" class="btn">Save Vitals</button>
</form>
                    <hr class="divider no-print">
                    <h3>Recent Vitals History</h3>
                    <div id="vitals-history-table"> <!-- This ID is used by AJAX, print wrapper is the fieldset -->
                    <?php if (!empty($vital_signs)): ?>
                        <div class="table-wrapper">
                        <table>
                            <thead><tr><th>Timestamp</th><th>BP</th><th>HR</th><th>Temp</th><th>RR</th><th>SpO2</th><th>Pain</th><th>Recorded By</th></tr></thead>
                            <tbody>
                                <?php foreach ($vital_signs as $vital): ?>
                                    <tr>
                                        <td data-label="Timestamp"><?php echo date('m-d-Y h:i A', strtotime($vital['recorded_at'])); ?></td>
                                        <td data-label="BP"><?php echo htmlspecialchars($vital['blood_pressure'] ?? '-'); ?></td>
                                        <td data-label="HR"><?php echo htmlspecialchars($vital['heart_rate'] ?? '-'); ?></td>
                                        <td data-label="Temp"><?php echo htmlspecialchars($vital['temperature'] ?? '-'); ?></td>
                                        <td data-label="RR"><?php echo htmlspecialchars($vital['respiratory_rate'] ?? '-'); ?></td>
                                        <td data-label="SpO2"><?php echo htmlspecialchars($vital['oxygen_saturation'] ?? '-'); ?></td>
                                        <td data-label="Pain"><?php echo htmlspecialchars($vital['pain_scale'] ?? '-'); ?></td>
                                        <td data-label="Recorded By"><?php echo htmlspecialchars(($vital['rec_fname'] ?? '') . ' ' . ($vital['rec_lname'] ?? $vital['recorder_username'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                    <?php else: ?>
                        <p id="no-vitals-msg">No recent vital signs recorded.</p>
                    <?php endif; ?>
                    </div>
                </fieldset>




                

                <!-- Section: Administered Medication Logs -->
                <fieldset class="chart-section" id="administered-mar-wrapper">
    <legend><i class="fas fa-pills"></i> Medication Administration Record (MAR)</legend>
    
    <form method="POST" class="no-print" style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #ddd;">
        <h3 style="margin-top: 0; font-size: 16px; margin-bottom: 15px;">Add New Medication</h3>
        <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
        
        <div class="form-row">
            <div class="input-group" style="flex: 2;">
                <label>Medication Name:</label>
                <input type="text" name="med_name" required placeholder="e.g., Paracetamol" style="width: 100%;">
            </div>
            <div class="input-group" style="flex: 1;">
                <label>Dosage:</label>
                <input type="text" name="dosage" required placeholder="e.g., 500mg" style="width: 100%;">
            </div>
            <div class="input-group" style="flex: 1;">
                <label>Route:</label>
                <input type="text" name="route" required placeholder="e.g., PO (Oral)" style="width: 100%;">
            </div>
        </div>
        <div class="form-row" style="margin-top: 10px;">
            <div class="input-group" style="flex: 1;">
                <label>Status:</label>
                <select name="status" required style="width: 100%; padding: 8px;">
                    <option value="Given" selected>Given</option>
                    <option value="Held">Held</option>
                    <option value="Refused">Refused</option>
                </select>
            </div>
            <div class="input-group" style="flex: 3;">
                <label>Notes (Optional):</label>
                <input type="text" name="notes" placeholder="Enter any notes or reasons..." style="width: 100%;">
            </div>
        </div>
        <button type="submit" name="add_mar_entry" class="btn btn-success" style="margin-top: 15px;"><i class="fas fa-plus"></i> Save to MAR</button>
    </form>
    
    <div id="med-logs-list">
        <h3 style="font-size: 16px; margin-bottom: 10px;">MAR History</h3>
        <?php if (!empty($medication_logs)): ?>
            <div class="table-wrapper">
            <table>
                 <thead style="background-color: #f2f2f2;">
                     <tr>
                         <th>Time</th>
                         <th>Medication</th>
                         <th>Dosage</th>
                         <th>Route</th>
                         <th>Status</th>
                         <th>Notes</th>
                     </tr>
                 </thead>
                <tbody>
                    <?php foreach ($medication_logs as $log): ?>
                        <tr>
                            <td data-label="Time"><?php echo date('m-d h:i A', strtotime($log['date_administered'])); ?></td>
                            <td data-label="Medication"><strong><?php echo htmlspecialchars($log['medication_name']); ?></strong></td>
                            <td data-label="Dosage"><?php echo htmlspecialchars($log['dosage']); ?></td>
                            <td data-label="Route"><?php echo htmlspecialchars($log['route'] ?? '-'); ?></td>
                            <td data-label="Status"><strong><?php echo htmlspecialchars($log['status'] ?? 'Given'); ?></strong></td>
                            <td data-label="Notes"><?php echo htmlspecialchars($log['notes'] ?? '-'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php else: ?>
            <p id="no-med-logs-msg" style="color:#888; font-style: italic;">No medications recorded yet.</p>
        <?php endif; ?>
    </div>
 </fieldset>

                <!-- Section: Nurse Notes -->
                <fieldset class="chart-section" id="notes-wrapper">
                    <legend><i class="fas fa-notes-medical"></i> Nurse Notes</legend>
                    <form method="POST" class="no-print" id="form-nurse-note">
    <h3>Add New Nurse Note</h3>
    
    <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
    <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
    
    <div class="input-group">
        <label for="note_text">Note Text:</label>
        <textarea id="note_text" name="note_text" rows="3" placeholder="Enter your clinical note here..." required style="width: 100%; padding: 8px;"></textarea>
    </div>
    <button type="submit" name="add_nurse_note" class="btn" style="margin-top: 10px;">Save Note</button>
</form>
                    <hr class="divider no-print">
                    <h3>Notes History</h3>
                     <div id="progress-notes-list">
                    <?php if (!empty($progress_notes)): ?>
                        <div class="table-wrapper">
                        <table>
                            <thead><tr><th>Timestamp</th><th>Note Type</th><th>Note</th><th>Author</th><th>Role</th></tr></thead>
                            <tbody>
                                <?php foreach ($progress_notes as $note): ?>
                                    <tr class="note-type-<?php echo str_replace(' ', '-', strtolower($note['note_type'])); ?>">
                                        <td data-label="Timestamp"><?php echo date('m-d-Y h:i A', strtotime($note['created_at'])); ?></td>
                                        <td data-label="Note Type"><strong><?php echo htmlspecialchars($note['note_type']); ?></strong></td>
                                        <td data-label="Note"><?php echo nl2br(htmlspecialchars($note['note_text'])); ?></td>
                                        <td data-label="Author"><?php echo htmlspecialchars(($note['author_fname'] ?? '') . ' ' . ($note['author_lname'] ?? $note['author_username'])); ?></td>
                                        <td data-label="Role"><?php echo ucfirst(htmlspecialchars($note['author_role'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                    <?php else: ?>
                        <p id="no-progress-notes-msg">No progress notes found.</p>
                    <?php endif; ?>
                    </div>
                </fieldset>

                <!-- Section: IV Infusions -->
                <fieldset class="chart-section" id="iv-wrapper">
    <legend><i class="fas fa-tint"></i> IV Infusions</legend>
    
    <form method="POST" class="no-print" id="form-start-iv">
        <h3>Start New IV</h3>
        <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
        
        <div class="form-row">
            <div class="input-group">
                <label for="iv_fluid_type">Fluid Type:</label>
                <input type="text" id="iv_fluid_type" name="iv_fluid_type" required> 
            </div>
            <div class="input-group">
                <label for="iv_rate">Rate:</label>
                <input type="text" id="iv_rate" name="iv_rate" placeholder="e.g., 100 ml/hr" required> 
            </div>
        </div>
        <div class="input-group">
            <label for="iv_site">Site:</label>
            <input type="text" id="iv_site" name="iv_site" placeholder="e.g., Left AC" required> 
        </div>
        <button type="submit" name="start_iv" class="btn">Start IV</button>
    </form>
    
    <hr class="divider no-print">
    <h3>IV History</h3>
    <div id="iv-history-list">
    <?php if (!empty($iv_infusions)): ?>
        <div class="table-wrapper">
        <table>
            <thead><tr><th>Start Time</th><th>Fluid</th><th>Rate</th><th>Site</th><th>Started By</th><th>Stop Time</th><th>Stopped By</th><th class="no-print">Action</th></tr></thead>
            <tbody>
                <?php foreach ($iv_infusions as $iv): ?>
                    <tr id="iv-row-<?php echo $iv['id']; ?>">
                        <td data-label="Start Time"><?php echo date('m-d-Y h:i A', strtotime($iv['start_time'])); ?></td>
                        <td data-label="Fluid"><?php echo htmlspecialchars($iv['fluid_name']); ?></td>
                        <td data-label="Rate"><?php echo htmlspecialchars($iv['rate']); ?></td>
                        <td data-label="Site"><?php echo htmlspecialchars($iv['site']); ?></td>
                        <td data-label="Started By"><?php echo htmlspecialchars($iv['starter_username']); ?></td>
                        
                        <?php if (empty($iv['stop_time'])): ?>
                            <td data-label="Stop Time" class="iv-status-active">Active</td>
                            <td data-label="Stopped By">-</td>
                            <td data-label="Action" class="no-print">
                                <form method="POST" class="stop-iv-form">
                                    <input type="hidden" name="iv_infusion_id" value="<?php echo $iv['id']; ?>">
                                    <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
                                    <button type="submit" name="stop_iv" class="btn btn-small btn-danger">Stop IV</button>
                                </form>
                            </td>
                        <?php else: ?>
                            <td data-label="Stop Time"><?php echo date('m-d-Y h:i A', strtotime($iv['stop_time'])); ?></td>
                            <td data-label="Stopped By"><?php echo htmlspecialchars($iv['stopper_username'] ?? 'N/A'); ?></td>
                            <td data-label="Action" class="no-print">Completed</td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php else: ?>
        <p id="no-iv-history-msg">No IV infusions recorded.</p>
    <?php endif; ?>
    </div>
</fieldset>

                <fieldset class="chart-section" id="io-wrapper">
    <legend><i class="fas fa-balance-scale"></i> Intake & Output (I&O)</legend>
    
    <form method="POST" class="no-print" id="form-add-io">
    <h3>Add Intake / Output</h3>
    
    <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
    <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
    
    <div class="form-row" style="display: flex; gap: 15px; flex-wrap: wrap;">
        <div class="input-group" style="flex: 1; min-width: 120px;">
            <label>Date:</label>
            <input type="date" name="shift_date" value="<?php echo date('Y-m-d'); ?>" required style="width: 100%; padding: 8px; box-sizing: border-box;">
        </div>
        
        <div class="input-group" style="flex: 1; min-width: 120px;">
            <label>Exact Time:</label>
            <input type="time" name="exact_time" value="<?php echo date('H:i'); ?>" required style="width: 100%; padding: 8px; box-sizing: border-box;">
        </div>

        <div class="input-group" style="flex: 1; min-width: 120px;">
            <label>Shift:</label>
            <select name="shift_time" required style="width: 100%; padding: 8px; box-sizing: border-box;">
                <option value="Day">Day (1st Shift)</option>
                <option value="Evening">Evening (2nd Shift)</option>
                <option value="Night">Night (3rd Shift)</option> 
            </select>
        </div>
    </div>

    <div class="form-row" style="display: flex; gap: 15px; flex-wrap: wrap; margin-top: 10px;">
        <div class="input-group" style="flex: 1; min-width: 120px;">
            <label>Type:</label>
            <select name="entry_type" required style="width: 100%; padding: 8px; box-sizing: border-box;">
                <option value="Intake">Intake</option>
                <option value="Output">Output</option>
            </select>
        </div>
        
        <div class="input-group" style="flex: 1; min-width: 120px;">
            <label>Fluid / Item:</label>
            <select name="source_description" required style="width: 100%; padding: 8px; box-sizing: border-box;">
                <optgroup label="Intake">
                    <option value="IV Fluid">IV</option>
                    <option value="Water">Water</option>
                    <option value="Breastfeed">Breastfeed</option>
                    <option value="Oral Meds/Fluid">Oral Meds/Fluid</option>
                </optgroup>
                <optgroup label="Output">
                    <option value="Urine">Urine</option>
                    <option value="Stool">Stool</option>
                    <option value="Drain">Drain / Tube</option>
                    <option value="Emesis">Emesis (Vomit)</option>
                </optgroup>
                <option value="Other">Other</option>
            </select>
        </div>

        <div class="input-group" style="flex: 1; min-width: 120px;">
            <label>Volume:</label>
            <input type="number" name="volume_ml" required placeholder="e.g. 250" style="width: 100%; padding: 8px; box-sizing: border-box;">
        </div>
    </div>
    <button type="submit" name="add_io" class="btn btn-primary" style="margin-top: 15px;">+ Save I&O</button>
</form>
    
    <hr class="divider no-print">
    <h3>I&O History</h3>
    <div id="io-history-list">
    <?php if (!empty($intake_output)): ?>
       <div class="table-wrapper">
    <table>
        <thead style="background-color: #f2f2f2;">
            <tr>
                <th>Date & Time</th>
                <th>Shift</th>
                <th>Type</th>
                <th>Fluid / Item</th>
                <th>Volume/Amount</th>
                <th>Nurse</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($intake_output as $io): ?>
                <tr>
                    <td data-label="Date & Time"><?php echo date('M d, Y h:i A', strtotime($io['recorded_at'])); ?></td>
                    
                    <td data-label="Shift"><?php echo htmlspecialchars($io['shift_time']); ?></td>
                    
                    <td data-label="Type">
                        <strong style="color: <?php echo ($io['entry_type'] == 'Intake') ? 'green' : 'orange'; ?>;">
                            <?php echo htmlspecialchars($io['entry_type']); ?>
                        </strong>
                    </td>
                    
                    <td data-label="Fluid / Item"><?php echo htmlspecialchars($io['source_description'] ?? 'N/A'); ?></td>
                    
                    <td data-label="Volume"><?php echo htmlspecialchars($io['volume_ml']); ?> mL</td>
                    <td data-label="Nurse"><?php echo htmlspecialchars($io['recorder_username']); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
    <?php else: ?>
        <p id="no-io-history-msg">No I&O data recorded.</p>
    <?php endif; ?>
    </div>
</fieldset>

                <!-- Section: Lab Results -->
                <fieldset class="chart-section" id="lab-wrapper">
    <legend><i class="fas fa-vials"></i> Lab Results</legend>
    
    <form method="POST" class="no-print" id="form-add-lab">
        <h3>Add New Result</h3>
        
        <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query ?? $patient['id']); ?>">
        
        <div class="form-row">
            <div class="input-group">
                <label>Select Test (From Guide):</label>
                <select name="lab_test_name" required style="width: 100%; padding: 8px;">
                    <option value="" disabled selected>-- Select --</option>
                    <option value="Blood Typing">Blood Typing</option>
                    <option value="CBC">CBC</option>
                    <option value="Urinalysis">Urinalysis</option>
                </select>
            </div>
            <div class="input-group">
                <label>Result / Interpretation:</label>
                <input type="text" name="lab_result_value" required placeholder="Enter values or findings..." style="width: 100%;">
            </div>
        </div>
        <button type="submit" name="add_lab_result" class="btn btn-primary" style="margin-top: 15px;">+ Save Result</button>
    </form>
    
    <hr class="divider no-print">
    
    <div id="lab-history-list">
        <?php if (!empty($lab_results)): ?>
            <div class="table-wrapper">
            <table>
                 <thead style="background-color: #f2f2f2;">
                     <tr>
                         <th>Resulted Time</th>
                         <th>Test Name</th>
                         <th>Result</th>
                         <th>Status</th>
                     </tr>
                 </thead>
                <tbody>
                    <?php foreach ($lab_results as $lab): ?>
                        <tr>
                            <td data-label="Resulted"><?php echo date('m-d-Y h:i A', strtotime($lab['result_datetime'] ?? $lab['created_at'])); ?></td>
                            <td data-label="Test Name"><strong><?php echo htmlspecialchars($lab['test_name']); ?></strong></td>
                            <td data-label="Result"><?php echo htmlspecialchars($lab['result_value']); ?></td>
                            <td data-label="Status"><?php echo htmlspecialchars($lab['status']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php else: ?>
            <p id="no-lab-history-msg" style="color:#888; font-style: italic;">No lab results on file.</p>
        <?php endif; ?>
    </div>
</fieldset>

                <!-- Section: Discharge Summary -->
                

            </div>
        <?php else: ?>
            <!-- NFC SCAN PROMPT (Replaces Search Bar) -->
            <div class="nfc-prompt-container no-print">
                <div class="nfc-icon-circle">
                     <i class="fas fa-wifi fa-3x" style="color: #4a7ff4;"></i>
                </div>
                <h2>Ready to Scan</h2>
                <p>Please tap a Patient NFC Tag to load their chart.</p>
            </div>
        <?php endif; ?>
    </div>

    <!-- NEW: Print Modal HTML -->
    <div id="print-modal-backdrop" class="modal-backdrop no-print">
        <div class="modal-content">
            <div class="modal-header">
                <h3>Select Sections to Print</h3>
                <button id="print-modal-close" class="modal-close">&times;</button>
            </div>
            <div class="modal-body" id="print-options-list">
                <label><input type="checkbox" class="print-opt-all" id="print-select-all"> <strong>Select All</strong></label>
                <hr>
                <label><input type="checkbox" class="print-opt" value="demographics-wrapper"> Demographics & Admission</label>
                <label><input type="checkbox" class="print-opt" value="vitals-wrapper"> Vital Signs</label>
                <label><input type="checkbox" class="print-opt" value="administered-mar-wrapper"> Medication Administration History</label>
                <label><input type="checkbox" class="print-opt" value="notes-wrapper"> Nurse Notes</label>
                <label><input type="checkbox" class="print-opt" value="iv-wrapper"> IV Infusions</label>
                <label><input type="checkbox" class="print-opt" value="io-wrapper"> Intake & Output (I&O)</label>
                <label><input type="checkbox" class="print-opt" value="labs-wrapper"> Lab Results</label>
                <label><input type="checkbox" class="print-opt" value="clinical-history-wrapper"> Clinical History</label>
            </div>
            <div class="modal-footer">
                <button id="print-modal-cancel" class="btn btn-secondary">Cancel</button>
                <button id="print-modal-submit" class="btn btn-primary"><i class="fas fa-print"></i> Print Selected</button>
            </div>
        </div>
    </div>

    <!-- The Universal AJAX handler -->
    <script src="ajax-handler.js" defer></script>

    <!-- NEW: Print JavaScript (Corrected) -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Live Clock Logic
            function updateClock() {
                const clockElement = document.getElementById('live-clock');
                if (clockElement) {
                    const now = new Date();
                    clockElement.textContent = now.toLocaleTimeString();
                }
            }
            setInterval(updateClock, 1000);
            updateClock(); // Run immediately

            const printModalBackdrop = document.getElementById('print-modal-backdrop');
            const openModalBtn = document.getElementById('open-print-modal-btn');
            const closeModalBtn = document.getElementById('print-modal-close');
            const cancelModalBtn = document.getElementById('print-modal-cancel');
            const submitPrintBtn = document.getElementById('print-modal-submit');
            const selectAllCheckbox = document.getElementById('print-select-all');
            const allOptionCheckboxes = document.querySelectorAll('.print-opt');
            const patientTitle = document.querySelector('.printable-section-title');

            if (openModalBtn) {
                openModalBtn.addEventListener('click', function() {
                    printModalBackdrop.style.display = 'flex';
                });
            }

            function closeModal() {
                printModalBackdrop.style.display = 'none';
            }

            if(closeModalBtn) closeModalBtn.addEventListener('click', closeModal);
            if(cancelModalBtn) cancelModalBtn.addEventListener('click', closeModal);
            
            if(printModalBackdrop) {
                printModalBackdrop.addEventListener('click', function(e) {
                    if (e.target === printModalBackdrop) {
                        closeModal();
                    }
                });
            }

            if(selectAllCheckbox) {
                selectAllCheckbox.addEventListener('change', function() {
                    allOptionCheckboxes.forEach(checkbox => {
                        checkbox.checked = selectAllCheckbox.checked;
                    });
                });
            }

            allOptionCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    if (!this.checked) {
                        if(selectAllCheckbox) selectAllCheckbox.checked = false;
                    } else {
                        // Check if all are checked
                        if (Array.from(allOptionCheckboxes).every(cb => cb.checked)) {
                            if(selectAllCheckbox) selectAllCheckbox.checked = true;
                        }
                    }
                });
            });

            if(submitPrintBtn) {
                submitPrintBtn.addEventListener('click', function() {
                    // Get all checked values
                    const selectedSectionIds = Array.from(allOptionCheckboxes)
                        .filter(cb => cb.checked)
                        .map(cb => cb.value);

                    if (selectedSectionIds.length === 0) {
                        alert("Please select at least one section to print.");
                        return;
                    }

                    // Add .printable-section class to selected sections
                    selectedSectionIds.forEach(id => {
                        const section = document.getElementById(id);
                        if (section) {
                            section.classList.add('printable-section');
                        }
                    });

                    // Show the title
                    if (patientTitle) {
                        // Use a class to show the title during print
                        patientTitle.classList.add('printable-section-title-show');
                    }

                    // Hide modal
                    closeModal();
                    
                    // Call print
                    window.print();
                });
            }
        });


        // Add a listener to clean up after printing
        window.onafterprint = function() {
            // Find and remove the class from all sections
            const printableSections = document.querySelectorAll('.printable-section');
            printableSections.forEach(section => {
                section.classList.remove('printable-section');
            });

            // Hide the title again
            const patientTitle = document.querySelector('.printable-section-title');
            if (patientTitle) {
                patientTitle.classList.remove('printable-section-title-show');
            }
        };
    </script>
    <script>
document.addEventListener("DOMContentLoaded", function () {

    const sidebar = document.getElementById("sidebar");
    const openBtn = document.getElementById("openSidebar");
    const closeBtn = document.getElementById("closeSidebar");
    const mainContent = document.querySelector(".main-content");

    openBtn.addEventListener("click", function () {
        sidebar.classList.add("open");
        sidebar.classList.remove("closed");
    });

    closeBtn.addEventListener("click", function () {
        sidebar.classList.remove("open");
        sidebar.classList.add("closed");
    });

});
</script>

</body>
</html>