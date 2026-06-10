<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Check if user is logged in and is a nurse
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true || $_SESSION["role"] !== 'nurse') {
    header("location: login.php?error=unauthorized");
    exit;
}
// Session Timeout Check
$timeout_duration = 1800; // 30 minutes
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
    session_unset(); session_destroy(); header("location: login.php?timeout=true"); exit;
}
$_SESSION['last_activity'] = time(); // Update activity

// Include database connection and audit function
require_once 'db_setup.php'; // Or db_connect.php
require_once 'audit_log_function.php';

$nurse_id = $_SESSION["user_id"];
$nurse_username = $_SESSION["username"];
$patient = null;
$prescriptions_pending = []; // Only pending for action
$medication_logs = []; // History
$vital_signs = []; // History
$progress_notes = []; // History (all types) + Add Nurse Note form
$iv_infusions = []; // History + Add Start/Stop form
$intake_output = []; // History + Add I&O form
$lab_results = []; // History
$discharge_summary = null; // Display only
$message = '';
$search_query = '';
$patient_id = null;
$load_by_nfc_uid = null;

// --- Check for NFC UID from URL ---
if (isset($_GET['nfc_uid'])) {
    $load_by_nfc_uid = filter_var(trim($_GET['nfc_uid']), FILTER_SANITIZE_STRING);
    if (!empty($load_by_nfc_uid)) {
        $search_query = $load_by_nfc_uid;
        // $message = "<div class='message info'>Loading patient via NFC Tag ID: " . htmlspecialchars($load_by_nfc_uid) . "</div>";
    }
}

// --- Process POST Actions (Vitals, Notes, I&O, IVs, Med Log) ---
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Determine which form was submitted
    if (isset($_POST['log_medication'])) {
        // --- Handle Medication Logging ---
        $prescription_id_to_log = filter_input(INPUT_POST, 'prescription_id', FILTER_VALIDATE_INT);
        $patient_id_for_log = filter_input(INPUT_POST, 'patient_id_for_log', FILTER_VALIDATE_INT);
        $med_name = filter_input(INPUT_POST, 'med_name', FILTER_SANITIZE_STRING);
        $med_dosage = filter_input(INPUT_POST, 'med_dosage', FILTER_SANITIZE_STRING);
        $med_route = filter_input(INPUT_POST, 'med_route', FILTER_SANITIZE_STRING);
        $log_notes = filter_input(INPUT_POST, 'log_notes', FILTER_SANITIZE_STRING);

        if ($prescription_id_to_log && $patient_id_for_log && $med_name && $med_dosage) {
            $conn->begin_transaction();
            try {
                $sql_log = "INSERT INTO medication_logs (patient_id, prescription_id, medication_name, dosage, route, administered_by_nurse_id, notes) VALUES (?, ?, ?, ?, ?, ?, ?)";
                $stmt_log = $conn->prepare($sql_log);
                if (!$stmt_log) throw new Exception("Prepare failed (log): " . $conn->error);
                $stmt_log->bind_param("iisssis", $patient_id_for_log, $prescription_id_to_log, $med_name, $med_dosage, $med_route, $nurse_id, $log_notes);
                if (!$stmt_log->execute()) throw new Exception("Execute failed (log): " . $stmt_log->error);
                $log_id = $conn->insert_id; // Get ID for audit log
                $stmt_log->close();

                $sql_update = "UPDATE prescriptions SET status = 'administered' WHERE id = ? AND status = 'pending'";
                $stmt_update = $conn->prepare($sql_update);
                if (!$stmt_update) throw new Exception("Prepare failed (update presc): " . $conn->error);
                $stmt_update->bind_param("i", $prescription_id_to_log);
                if (!$stmt_update->execute()) throw new Exception("Execute failed (update presc): " . $stmt_update->error);
                $stmt_update->close();

                $conn->commit();
                $message = "<div class='message success'>Medication logged successfully.</div>";
                log_audit($conn, $nurse_id, $nurse_username, 'LOG_MEDICATION', 'MedicationLog', $log_id, "Logged admin for Patient ID {$patient_id_for_log}, Presc ID {$prescription_id_to_log}");
                $patient_id = $patient_id_for_log;

            } catch (Exception $e) {
                $conn->rollback();
                $message = "<div class='message error'>Error logging medication: " . htmlspecialchars($e->getMessage()) . "</div>";
                error_log("Medication Log Error: " . $e->getMessage());
                $patient_id = $patient_id_for_log;
            }
        } else {
            $message = "<div class='message error'>Invalid data for logging medication.</div>";
            $patient_id = filter_input(INPUT_POST, 'patient_id_for_log', FILTER_VALIDATE_INT);
        }

    } elseif (isset($_POST['add_vitals'])) {
        // --- Handle Add Vital Signs ---
        $patient_id_vitals = filter_input(INPUT_POST, 'patient_id_vitals', FILTER_VALIDATE_INT);
        $bp = filter_input(INPUT_POST, 'bp', FILTER_SANITIZE_STRING);
        $hr = filter_input(INPUT_POST, 'hr', FILTER_VALIDATE_INT);
        $temp = filter_input(INPUT_POST, 'temp', FILTER_VALIDATE_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        $rr = filter_input(INPUT_POST, 'rr', FILTER_VALIDATE_INT);
        $spo2 = filter_input(INPUT_POST, 'spo2', FILTER_VALIDATE_INT);
        $pain = filter_input(INPUT_POST, 'pain', FILTER_VALIDATE_INT);

        if ($patient_id_vitals && ($bp || $hr || $temp || $rr || $spo2 || isset($pain))) { // Check if at least one value provided
             try {
                 $sql = "INSERT INTO vital_signs (patient_id, recorded_by_user_id, blood_pressure, heart_rate, temperature, respiratory_rate, oxygen_saturation, pain_scale) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
                 $stmt = $conn->prepare($sql);
                  if (!$stmt) throw new Exception("Prepare failed (Add Vitals): " . $conn->error);

                 // Use null for empty values that are allowed to be null
                 $bp_param = !empty($bp) ? $bp : null;
                 $hr_param = ($hr !== false && $hr >= 0) ? $hr : null;
                 $temp_param = ($temp !== false) ? $temp : null;
                 $rr_param = ($rr !== false && $rr >= 0) ? $rr : null;
                 $spo2_param = ($spo2 !== false && $spo2 >= 0 && $spo2 <= 100) ? $spo2 : null;
                 $pain_param = ($pain !== false && $pain >= 0 && $pain <= 10) ? $pain : null;

                 $stmt->bind_param("iisidiii", $patient_id_vitals, $nurse_id, $bp_param, $hr_param, $temp_param, $rr_param, $spo2_param, $pain_param);
                 if ($stmt->execute()) {
                     $vitals_id = $conn->insert_id;
                     $message = "<div class='message success'>Vital signs recorded successfully.</div>";
                     log_audit($conn, $nurse_id, $nurse_username, 'RECORD_VITALS', 'VitalSign', $vitals_id, "Vitals added for Patient ID {$patient_id_vitals}");
                 } else {
                     throw new Exception("Execute failed (Add Vitals): " . $stmt->error);
                 }
                 $stmt->close();
                 $patient_id = $patient_id_vitals; // Keep patient loaded
             } catch (Exception $e) {
                 $message = "<div class='message error'>Error recording vitals: " . htmlspecialchars($e->getMessage()) . "</div>";
                 error_log("Add Vitals Error: " . $e->getMessage());
                  $patient_id = $patient_id_vitals;
             }
        } else {
             $message = "<div class='message error'>Please enter at least one vital sign value.</div>";
             $patient_id = filter_input(INPUT_POST, 'patient_id_vitals', FILTER_VALIDATE_INT);
        }

    } elseif (isset($_POST['add_nurse_note'])) {
        // --- Handle Add Nurse Note ---
        $patient_id_note = filter_input(INPUT_POST, 'patient_id_note', FILTER_VALIDATE_INT);
        $note_text = trim(filter_input(INPUT_POST, 'note_text', FILTER_SANITIZE_STRING));

        if ($patient_id_note && !empty($note_text)) {
            try {
                $sql = "INSERT INTO progress_notes (patient_id, note_type, note_text, created_by_user_id) VALUES (?, 'Nurse Note', ?, ?)";
                $stmt = $conn->prepare($sql);
                if (!$stmt) throw new Exception("Prepare failed (Add Nurse Note): " . $conn->error);
                $stmt->bind_param("isi", $patient_id_note, $note_text, $nurse_id);
                if ($stmt->execute()) {
                    $note_id = $conn->insert_id;
                    $message = "<div class='message success'>Nurse note added successfully.</div>";
                    log_audit($conn, $nurse_id, $nurse_username, 'ADD_NURSE_NOTE', 'ProgressNote', $note_id, "Note added for Patient ID {$patient_id_note}");
                } else {
                    throw new Exception("Execute failed (Add Nurse Note): " . $stmt->error);
                }
                $stmt->close();
                $patient_id = $patient_id_note;
            } catch (Exception $e) {
                $message = "<div class='message error'>Error adding nurse note: " . htmlspecialchars($e->getMessage()) . "</div>";
                error_log("Add Nurse Note Error: " . $e->getMessage());
                $patient_id = $patient_id_note;
            }
        } else {
             $message = "<div class='message error'>Note text cannot be empty.</div>";
             $patient_id = filter_input(INPUT_POST, 'patient_id_note', FILTER_VALIDATE_INT);
        }

    } elseif (isset($_POST['add_io_entry'])) {
        // --- Handle Add Intake/Output Entry ---
         $patient_id_io = filter_input(INPUT_POST, 'patient_id_io', FILTER_VALIDATE_INT);
         $shift_date = filter_input(INPUT_POST, 'shift_date', FILTER_SANITIZE_STRING);
         $shift_time = filter_input(INPUT_POST, 'shift_time', FILTER_SANITIZE_STRING);
         $entry_type = filter_input(INPUT_POST, 'entry_type', FILTER_SANITIZE_STRING); // 'Intake' or 'Output'
         $source_description = trim(filter_input(INPUT_POST, 'source_description', FILTER_SANITIZE_STRING));
         $volume_ml = filter_input(INPUT_POST, 'volume_ml', FILTER_VALIDATE_INT);

         // Basic Validation
         if ($patient_id_io && !empty($shift_date) && !empty($shift_time) && in_array($shift_time, ['Day', 'Evening', 'Night'])
             && !empty($entry_type) && in_array($entry_type, ['Intake', 'Output']) && !empty($source_description)
             && ($volume_ml !== false && $volume_ml >= 0))
         {
             try {
                $sql = "INSERT INTO intake_output (patient_id, shift_date, shift_time, entry_type, source_description, volume_ml, recorded_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($sql);
                 if (!$stmt) throw new Exception("Prepare failed (Add I&O): " . $conn->error);
                $stmt->bind_param("issssis", $patient_id_io, $shift_date, $shift_time, $entry_type, $source_description, $volume_ml, $nurse_id);
                if ($stmt->execute()) {
                     $io_id = $conn->insert_id;
                    $message = "<div class='message success'>Intake/Output entry recorded.</div>";
                     log_audit($conn, $nurse_id, $nurse_username, 'RECORD_IO', 'IntakeOutput', $io_id, "{$entry_type} recorded for Patient ID {$patient_id_io}");
                } else {
                     throw new Exception("Execute failed (Add I&O): " . $stmt->error);
                }
                $stmt->close();
                $patient_id = $patient_id_io;
             } catch (Exception $e) {
                 $message = "<div class='message error'>Error recording I&O: " . htmlspecialchars($e->getMessage()) . "</div>";
                 error_log("Add I&O Error: " . $e->getMessage());
                 $patient_id = $patient_id_io;
             }
         } else {
             $message = "<div class='message error'>Invalid data for Intake/Output entry.</div>";
              $patient_id = filter_input(INPUT_POST, 'patient_id_io', FILTER_VALIDATE_INT);
         }

    } elseif (isset($_POST['start_iv'])) {
        // --- Handle Start IV Infusion ---
        $patient_id_iv = filter_input(INPUT_POST, 'patient_id_iv', FILTER_VALIDATE_INT);
        $fluid_name = trim(filter_input(INPUT_POST, 'fluid_name', FILTER_SANITIZE_STRING));
        $rate = trim(filter_input(INPUT_POST, 'rate', FILTER_SANITIZE_STRING));
        $site = trim(filter_input(INPUT_POST, 'site', FILTER_SANITIZE_STRING));
        $start_time = filter_input(INPUT_POST, 'start_time', FILTER_SANITIZE_STRING); // Assumes datetime-local input
        $iv_notes = trim(filter_input(INPUT_POST, 'iv_notes', FILTER_SANITIZE_STRING));

         if ($patient_id_iv && !empty($fluid_name) && !empty($start_time)) {
             $start_datetime = date('Y-m-d H:i:s', strtotime($start_time)); // Convert to MySQL format
             try {
                 $sql = "INSERT INTO iv_infusions (patient_id, fluid_name, rate, site, start_time, started_by_user_id, notes) VALUES (?, ?, ?, ?, ?, ?, ?)";
                 $stmt = $conn->prepare($sql);
                 if (!$stmt) throw new Exception("Prepare failed (Start IV): " . $conn->error);
                 $rate_param = !empty($rate) ? $rate : null;
                 $site_param = !empty($site) ? $site : null;
                 $notes_param = !empty($iv_notes) ? $iv_notes : null;
                 $stmt->bind_param("issssis", $patient_id_iv, $fluid_name, $rate_param, $site_param, $start_datetime, $nurse_id, $notes_param);
                 if ($stmt->execute()) {
                     $iv_id = $conn->insert_id;
                     $message = "<div class='message success'>IV Infusion started successfully.</div>";
                     log_audit($conn, $nurse_id, $nurse_username, 'START_IV', 'IVInfusion', $iv_id, "IV started for Patient ID {$patient_id_iv}");
                 } else {
                     throw new Exception("Execute failed (Start IV): " . $stmt->error);
                 }
                 $stmt->close();
                 $patient_id = $patient_id_iv;
             } catch (Exception $e) {
                 $message = "<div class='message error'>Error starting IV: " . htmlspecialchars($e->getMessage()) . "</div>";
                 error_log("Start IV Error: " . $e->getMessage());
                 $patient_id = $patient_id_iv;
             }
         } else {
             $message = "<div class='message error'>Fluid Name and Start Time are required to start an IV.</div>";
              $patient_id = filter_input(INPUT_POST, 'patient_id_iv', FILTER_VALIDATE_INT);
         }

    } elseif (isset($_POST['stop_iv'])) {
        // --- Handle Stop IV Infusion ---
        $iv_id_to_stop = filter_input(INPUT_POST, 'iv_id_to_stop', FILTER_VALIDATE_INT);
        $patient_id_iv = filter_input(INPUT_POST, 'patient_id_iv_stop', FILTER_VALIDATE_INT); // Need patient ID to reload chart
        $stop_time = filter_input(INPUT_POST, 'stop_time', FILTER_SANITIZE_STRING); // Assumes datetime-local

        if ($iv_id_to_stop && $patient_id_iv && !empty($stop_time)) {
             $stop_datetime = date('Y-m-d H:i:s', strtotime($stop_time));
             try {
                 $sql = "UPDATE iv_infusions SET stop_time = ?, stopped_by_user_id = ? WHERE id = ? AND stop_time IS NULL"; // Only stop if not already stopped
                 $stmt = $conn->prepare($sql);
                  if (!$stmt) throw new Exception("Prepare failed (Stop IV): " . $conn->error);
                 $stmt->bind_param("sii", $stop_datetime, $nurse_id, $iv_id_to_stop);
                 if ($stmt->execute()) {
                    if ($stmt->affected_rows > 0) {
                        $message = "<div class='message success'>IV Infusion stopped successfully.</div>";
                        log_audit($conn, $nurse_id, $nurse_username, 'STOP_IV', 'IVInfusion', $iv_id_to_stop, "IV stopped for Patient ID {$patient_id_iv}");
                    } else {
                         $message = "<div class='message info'>IV Infusion already stopped or not found.</div>";
                    }
                 } else {
                     throw new Exception("Execute failed (Stop IV): " . $stmt->error);
                 }
                 $stmt->close();
                 $patient_id = $patient_id_iv;
             } catch (Exception $e) {
                 $message = "<div class='message error'>Error stopping IV: " . htmlspecialchars($e->getMessage()) . "</div>";
                 error_log("Stop IV Error: " . $e->getMessage());
                  $patient_id = $patient_id_iv;
             }
        } else {
            $message = "<div class='message error'>Missing required information to stop IV.</div>";
             $patient_id = filter_input(INPUT_POST, 'patient_id_iv_stop', FILTER_VALIDATE_INT);
        }
    } // Add more elseif blocks for other POST actions if needed

     // Use the patient ID from the action to keep the chart loaded
     if ($patient_id !== null && empty($search_query)) {
         $search_query = $patient_id;
         $load_by_nfc_uid = null; // Ensure it searches by ID if reloaded after POST
     }

} // End POST handling

// --- Handle Patient Search (GET request) ---
elseif ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_GET['search_patient'])) {
    $search_query = trim($_GET['search_query'] ?? '');
    $load_by_nfc_uid = null; // Clear NFC load flag if doing a manual search
}

// --- Fetch Patient Data if Search Query Exists ---
// (Fetch logic remains the same as previous enhanced version,
// including different queries based on $load_by_nfc_uid, ctype_digit, or text search)
if (!empty($search_query)) {
    // ... (Patient Fetch Logic as in previous enhanced Nurse Dashboard) ...
     $stmt_patient = null;
     $sql_patient = "";

     try {
         if ($load_by_nfc_uid !== null) {
             $sql_patient = "SELECT p.*, u.username as doctor_username, u.first_name as doc_fname, u.last_name as doc_lname FROM patients p LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor' WHERE p.nfc_uid = ?";
             $stmt_patient = $conn->prepare($sql_patient);
             if (!$stmt_patient) throw new Exception("Prepare failed (NFC): " . $conn->error);
             $stmt_patient->bind_param("s", $load_by_nfc_uid);
         } elseif (ctype_digit($search_query)) {
             $sql_patient = "SELECT p.*, u.username as doctor_username, u.first_name as doc_fname, u.last_name as doc_lname FROM patients p LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor' WHERE p.id = ?";
             $stmt_patient = $conn->prepare($sql_patient);
             if (!$stmt_patient) throw new Exception("Prepare failed (ID): " . $conn->error);
             $patient_id_search = intval($search_query);
             $stmt_patient->bind_param("i", $patient_id_search);
         } else {
             $sql_patient = "SELECT p.*, u.username as doctor_username, u.first_name as doc_fname, u.last_name as doc_lname FROM patients p LEFT JOIN users u ON p.assigned_doctor_id = u.id AND u.role = 'doctor' WHERE p.first_name LIKE ? OR p.last_name LIKE ?";
             $stmt_patient = $conn->prepare($sql_patient);
             if (!$stmt_patient) throw new Exception("Prepare failed (Name): " . $conn->error);
             $search_term = "%" . $search_query . "%";
             $stmt_patient->bind_param("ss", $search_term, $search_term);
         }

        if (!$stmt_patient->execute()) { throw new Exception("Execute failed (Patient Search): " . $stmt_patient->error); }
        $result_patient = $stmt_patient->get_result();

        if ($result_patient->num_rows > 0) {
            $patient = $result_patient->fetch_assoc();
            $patient_id = $patient['id']; // Get the actual patient ID

            // --- Fetch Related Data only if patient found ---
            if ($patient_id) {
                // Fetch Pending Prescriptions
                $sql_presc = "SELECT pr.*, u.username as prescriber_username, u.first_name as doc_fname, u.last_name as doc_lname FROM prescriptions pr JOIN users u ON pr.prescribed_by_doctor_id = u.id WHERE pr.patient_id = ? AND pr.status = 'pending' ORDER BY pr.date_prescribed DESC";
                $stmt_presc = $conn->prepare($sql_presc); if (!$stmt_presc) throw new Exception("P:Presc:".$conn->error); $stmt_presc->bind_param("i", $patient_id); if (!$stmt_presc->execute()) throw new Exception("E:Presc:".$stmt_presc->error); $result_presc = $stmt_presc->get_result(); while ($row = $result_presc->fetch_assoc()) { $prescriptions_pending[] = $row; } $stmt_presc->close();

                // Fetch Medication Logs (MAR)
                $sql_logs = "SELECT ml.*, u.username as nurse_username, u.first_name as nurse_fname, u.last_name as nurse_lname FROM medication_logs ml JOIN users u ON ml.administered_by_nurse_id = u.id WHERE ml.patient_id = ? ORDER BY ml.date_administered DESC LIMIT 20";
                $stmt_logs = $conn->prepare($sql_logs); if (!$stmt_logs) throw new Exception("P:Logs:".$conn->error); $stmt_logs->bind_param("i", $patient_id); if (!$stmt_logs->execute()) throw new Exception("E:Logs:".$stmt_logs->error); $result_logs = $stmt_logs->get_result(); while ($row = $result_logs->fetch_assoc()) { $medication_logs[] = $row; } $stmt_logs->close();

                // Fetch Vital Signs
                $sql_vitals = "SELECT vs.*, u.username as recorder_username, u.first_name as rec_fname, u.last_name as rec_lname FROM vital_signs vs JOIN users u ON vs.recorded_by_user_id = u.id WHERE vs.patient_id = ? ORDER BY vs.recorded_at DESC LIMIT 10";
                $stmt_vitals = $conn->prepare($sql_vitals); if (!$stmt_vitals) throw new Exception("P:Vitals:".$conn->error); $stmt_vitals->bind_param("i", $patient_id); if (!$stmt_vitals->execute()) throw new Exception("E:Vitals:".$stmt_vitals->error); $result_vitals = $stmt_vitals->get_result(); while ($row = $result_vitals->fetch_assoc()) { $vital_signs[] = $row; } $stmt_vitals->close();

                // Fetch Progress Notes
                $sql_notes = "SELECT pn.*, u.username as author_username, u.role as author_role, u.first_name as author_fname, u.last_name as author_lname FROM progress_notes pn JOIN users u ON pn.created_by_user_id = u.id WHERE pn.patient_id = ? ORDER BY pn.created_at DESC LIMIT 15";
                $stmt_notes = $conn->prepare($sql_notes); if (!$stmt_notes) throw new Exception("P:Notes:".$conn->error); $stmt_notes->bind_param("i", $patient_id); if (!$stmt_notes->execute()) throw new Exception("E:Notes:".$stmt_notes->error); $result_notes = $stmt_notes->get_result(); while ($row = $result_notes->fetch_assoc()) { $progress_notes[] = $row; } $stmt_notes->close();

                // Fetch IV Infusions
                $sql_iv = "SELECT iv.*, u_start.username as starter_username, u_stop.username as stopper_username FROM iv_infusions iv JOIN users u_start ON iv.started_by_user_id = u_start.id LEFT JOIN users u_stop ON iv.stopped_by_user_id = u_stop.id WHERE iv.patient_id = ? ORDER BY iv.start_time DESC LIMIT 10";
                $stmt_iv = $conn->prepare($sql_iv); if (!$stmt_iv) throw new Exception("P:IV:".$conn->error); $stmt_iv->bind_param("i", $patient_id); if (!$stmt_iv->execute()) throw new Exception("E:IV:".$stmt_iv->error); $result_iv = $stmt_iv->get_result(); while ($row = $result_iv->fetch_assoc()) { $iv_infusions[] = $row; } $stmt_iv->close();

                // Fetch Intake/Output
                $sql_io = "SELECT io.*, u.username as recorder_username FROM intake_output io JOIN users u ON io.recorded_by_user_id = u.id WHERE io.patient_id = ? ORDER BY io.shift_date DESC, FIELD(io.shift_time, 'Night', 'Evening', 'Day'), io.recorded_at DESC LIMIT 20";
                $stmt_io = $conn->prepare($sql_io); if (!$stmt_io) throw new Exception("P:IO:".$conn->error); $stmt_io->bind_param("i", $patient_id); if (!$stmt_io->execute()) throw new Exception("E:IO:".$stmt_io->error); $result_io = $stmt_io->get_result(); while ($row = $result_io->fetch_assoc()) { $intake_output[] = $row; } $stmt_io->close();

                // Fetch Lab Results
                $sql_labs = "SELECT * FROM lab_results WHERE patient_id = ? ORDER BY result_datetime DESC, collection_datetime DESC LIMIT 15";
                $stmt_labs = $conn->prepare($sql_labs); if (!$stmt_labs) throw new Exception("P:Labs:".$conn->error); $stmt_labs->bind_param("i", $patient_id); if (!$stmt_labs->execute()) throw new Exception("E:Labs:".$stmt_labs->error); $result_labs = $stmt_labs->get_result(); while ($row = $result_labs->fetch_assoc()) { $lab_results[] = $row; } $stmt_labs->close();

                // Fetch Discharge Summary
                $sql_discharge = "SELECT ds.*, u.username as physician_username FROM discharge_summaries ds JOIN users u ON ds.physician_id = u.id WHERE ds.patient_id = ? ORDER BY ds.discharge_date DESC LIMIT 1";
                $stmt_discharge = $conn->prepare($sql_discharge); if (!$stmt_discharge) throw new Exception("P:Discharge:".$conn->error); $stmt_discharge->bind_param("i", $patient_id); if (!$stmt_discharge->execute()) throw new Exception("E:Discharge:".$stmt_discharge->error); $result_discharge = $stmt_discharge->get_result(); if ($result_discharge->num_rows > 0) { $discharge_summary = $result_discharge->fetch_assoc(); } $stmt_discharge->close();
            }

        } else {
             if ($load_by_nfc_uid !== null) { $message .= "<div class='message error'>No patient found with NFC Tag ID: " . htmlspecialchars($load_by_nfc_uid) . ".</div>"; }
             else { $message .= "<div class='message'>No patients found matching criteria: ".htmlspecialchars($search_query).".</div>"; }
        }
        if($stmt_patient) $stmt_patient->close();

    } catch (Exception $e) {
        $message .= "<div class='message error'>Database Error: " . htmlspecialchars($e->getMessage()) . "</div>";
        error_log("Nurse Dashboard Data Fetch Error: " . $e->getMessage());
    }
}


// Close connection
if (isset($conn) && $conn instanceof mysqli) {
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
     <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
     <script src="https://cdn.jsdelivr.net/npm/chart.js"></script> <!-- Include Chart.js -->
</head>
<body>
    <header class="main-header">
        <div class="header-content">
            <h1 class="header-title">RTECES</h1>
            <div class="user-info">
                <span>Welcome, <?php echo htmlspecialchars($nurse_username); ?> (Nurse)</span>
                 | <a href="profile.php">My Profile</a>
                | <a href="logout.php" class="btn btn-logout">Logout</a>
            </div>
        </div>
        <div class="dashboard-subtitle">Nurse Dashboard</div>
    </header>

    <div class="container">
        <!-- Patient Search Form -->
        <div class="search-container">
            <h3><i class="fas fa-search"></i> Search Patient</h3>
            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="GET">
                <input type="text" name="search_query" placeholder="Enter Patient Name, ID, or NFC UID" value="<?php echo htmlspecialchars($search_query); ?>" required>
                <button type="submit" name="search_patient" class="btn">Search</button>
            </form>
        </div>

        <div id="ajax-message" class="message" style="display: none;"></div> <!-- For AJAX feedback -->
        <?php echo $message; // Display initial feedback messages ?>

        <?php if ($patient): ?>
            <div class="patient-chart">
                <!-- Patient Chart Header -->
                <h2><i class="fas fa-user-injured"></i> Patient Chart: <?php echo htmlspecialchars($patient['first_name']) . ' ' . htmlspecialchars($patient['last_name']); ?> (ID: <?php echo $patient['id']; ?>)</h2>
                <?php if ($patient['nfc_uid']): ?>
                    <p class="nfc-uid-display">NFC Tag ID: <?php echo htmlspecialchars($patient['nfc_uid']); ?></p>
                <?php endif; ?>
                <hr class="divider">

                <!-- Section: Patient Demographics -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-address-card"></i> Demographics & Admission</legend>
                    <!-- ... (Demographics display code ...) -->
                     <p><strong>DOB:</strong> <?php echo htmlspecialchars($patient['date_of_birth'] ?? 'N/A'); ?></p>
                     <p><strong>Gender:</strong> <?php echo htmlspecialchars($patient['gender'] ?? 'N/A'); ?></p>
                     <p><strong>Address:</strong> <?php echo htmlspecialchars($patient['address'] ?? 'N/A'); ?></p>
                     <p><strong>Phone:</strong> <?php echo htmlspecialchars($patient['phone_number'] ?? 'N/A'); ?></p>
                     <p><strong>Emergency Contact:</strong> <?php echo htmlspecialchars($patient['emergency_contact_name'] ?? 'N/A'); ?> (<?php echo htmlspecialchars($patient['emergency_contact_phone'] ?? 'N/A'); ?>)</p>
                     <p><strong>Admitted:</strong> <?php echo htmlspecialchars($patient['date_admitted'] ? date('Y-m-d H:i', strtotime($patient['date_admitted'])) : 'N/A'); ?></p>
                     <p><strong>Admitting Dx:</strong> <?php echo nl2br(htmlspecialchars($patient['admitting_diagnosis'] ?? 'N/A')); ?></p>
                     <p><strong>Assigned MD:</strong> <?php echo htmlspecialchars(($patient['doc_fname'] ?? '') . ' ' . ($patient['doc_lname'] ?? '(Unassigned)')); ?></p>
                     <p><strong>Allergies:</strong> <?php echo nl2br(htmlspecialchars($patient['allergies'] ?? 'N/A')); ?></p>
                     <p><strong>History:</strong> <?php echo nl2br(htmlspecialchars($patient['medical_history'] ?? 'N/A')); ?></p>
                </fieldset>

                <!-- Section: Vital Signs (Display & Add Form) -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-heartbeat"></i> Vital Signs</legend>
                     <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="add-vitals-form inline-form">
                        <h3>Record New Vitals</h3>
                        <input type="hidden" name="patient_id_vitals" value="<?php echo $patient['id']; ?>">
                        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query); ?>">
                        <div class="form-row">
                             <div class="input-group"><label for="bp">BP (mmHg):</label><input type="text" id="bp" name="bp" placeholder="e.g., 120/80"></div>
                             <div class="input-group"><label for="hr">HR (bpm):</label><input type="number" id="hr" name="hr" min="0"></div>
                             <div class="input-group"><label for="temp">Temp (°C):</label><input type="number" id="temp" name="temp" step="0.1" min="30" max="45"></div>
                        </div>
                         <div class="form-row">
                             <div class="input-group"><label for="rr">RR (br/min):</label><input type="number" id="rr" name="rr" min="0"></div>
                             <div class="input-group"><label for="spo2">SpO2 (%):</label><input type="number" id="spo2" name="spo2" min="0" max="100"></div>
                             <div class="input-group"><label for="pain">Pain (0-10):</label><input type="number" id="pain" name="pain" min="0" max="10"></div>
                        </div>
                        <button type="submit" name="add_vitals" class="btn btn-small">Record Vitals</button>
                    </form>
                    <hr class="divider">
                    <h3>Recent History</h3>
                    <div class="chart-container">
                        <canvas id="vitalsChart"></canvas>
                    </div>
                    <?php if (!empty($vital_signs)): ?>
                        <div class="table-wrapper"><table>
                            <thead><tr><th>Timestamp</th><th>BP</th><th>HR</th><th>Temp</th><th>RR</th><th>SpO2</th><th>Pain</th><th>Recorded By</th></tr></thead>
                            <tbody>
                                <?php foreach ($vital_signs as $vital): ?>
                                    <tr>
                                        <td data-label="Timestamp"><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($vital['recorded_at']))); ?></td>
                                        <td data-label="BP"><?php echo htmlspecialchars($vital['blood_pressure'] ?? '-'); ?></td>
                                        <td data-label="HR"><?php echo htmlspecialchars($vital['heart_rate'] ?? '-'); ?></td>
                                        <td data-label="Temp"><?php echo htmlspecialchars($vital['temperature'] ?? '-'); ?></td>
                                        <td data-label="RR"><?php echo htmlspecialchars($vital['respiratory_rate'] ?? '-'); ?></td>
                                        <td data-label="SpO2"><?php echo htmlspecialchars($vital['oxygen_saturation'] ?? '-'); ?></td>
                                        <td data-label="Pain"><?php echo htmlspecialchars($vital['pain_scale'] ?? '-'); ?></td>
                                        <td data-label="By"><?php echo htmlspecialchars($vital['recorder_username'] ?? 'N/A'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?><p>No recent vital signs recorded.</p><?php endif; ?>
                </fieldset>

                <!-- Section: Pending Prescriptions & Administration (AJAX) -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-pills"></i> Pending Prescriptions (MAR)</legend>
                    <div id="pending-prescriptions-list"> <!-- Target for AJAX updates -->
                        <?php if (!empty($prescriptions_pending)): ?>
                            <div class="table-wrapper"><table>
                                <thead><tr><th>Prescribed</th><th>Medication</th><th>Dosage/Route/Freq</th><th>Instructions</th><th>Prescriber</th><th>Action</th></tr></thead>
                                <tbody>
                                    <?php foreach ($prescriptions_pending as $presc): ?>
                                        <tr id="presc-row-<?php echo $presc['id']; ?>" class="pending-prescription">
                                            <td data-label="Prescribed"><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($presc['date_prescribed']))); ?></td>
                                            <td data-label="Medication"><?php echo htmlspecialchars($presc['medication_name']); ?></td>
                                            <td data-label="Dose/Route/Freq"><?php echo htmlspecialchars($presc['dosage']); ?> <?php echo htmlspecialchars($presc['route'] ?? ''); ?> <?php echo htmlspecialchars($presc['frequency'] ?? ''); ?></td>
                                            <td data-label="Instructions"><?php echo nl2br(htmlspecialchars($presc['instructions'] ?? '-')); ?></td>
                                            <td data-label="Prescriber"><?php echo htmlspecialchars($presc['prescriber_username'] ?? 'N/A'); ?></td>
                                            <td data-label="Action">
                                                <!-- Simplified form for AJAX -->
                                                <form onsubmit="logMedicationAjax(event, <?php echo $presc['id']; ?>, <?php echo $patient['id']; ?>)">
                                                     <input type="hidden" name="prescription_id_<?php echo $presc['id']; ?>" value="<?php echo $presc['id']; ?>">
                                                     <input type="hidden" name="patient_id_<?php echo $presc['id']; ?>" value="<?php echo $patient['id']; ?>">
                                                     <input type="hidden" name="med_name_<?php echo $presc['id']; ?>" value="<?php echo htmlspecialchars($presc['medication_name']); ?>">
                                                     <input type="hidden" name="med_dosage_<?php echo $presc['id']; ?>" value="<?php echo htmlspecialchars($presc['dosage']); ?>">
                                                     <input type="hidden" name="med_route_<?php echo $presc['id']; ?>" value="<?php echo htmlspecialchars($presc['route'] ?? ''); ?>">
                                                    <div class="input-group">
                                                        <label for="log_notes_<?php echo $presc['id']; ?>">Notes:</label>
                                                        <textarea id="log_notes_<?php echo $presc['id']; ?>" name="log_notes_<?php echo $presc['id']; ?>" rows="1" style="font-size: 0.9em;"></textarea>
                                                    </div>
                                                    <button type="submit" class="btn btn-small">Log Administered</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table></div>
                        <?php else: ?>
                            <p id="no-pending-presc-msg">No pending prescriptions for this patient.</p>
                        <?php endif; ?>
                    </div> <!-- /#pending-prescriptions-list -->
                </fieldset>

                <!-- Section: Administered Medication Logs -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-history"></i> Medication Administration History</legend>
                     <?php if (!empty($medication_logs)): ?>
                        <div class="table-wrapper"><table>
                            <thead><tr><th>Administered At</th><th>Medication</th><th>Dosage</th><th>Route</th><th>By Nurse</th><th>Notes</th></tr></thead>
                            <tbody>
                                <?php foreach ($medication_logs as $log): ?>
                                    <tr>
                                        <td data-label="Admin. At"><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($log['date_administered']))); ?></td>
                                        <td data-label="Medication"><?php echo htmlspecialchars($log['medication_name']); ?></td>
                                        <td data-label="Dosage"><?php echo htmlspecialchars($log['dosage']); ?></td>
                                        <td data-label="Route"><?php echo htmlspecialchars($log['route'] ?? '-'); ?></td>
                                        <td data-label="By"><?php echo htmlspecialchars($log['nurse_username'] ?? 'N/A'); ?></td>
                                        <td data-label="Notes"><?php echo nl2br(htmlspecialchars($log['notes'] ?? '-')); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?><p>No medication administration history found.</p><?php endif; ?>
                </fieldset>

                <!-- Section: Progress Notes (View & Add Nurse Note) -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-file-alt"></i> Progress Notes</legend>
                    <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="add-note-form inline-form">
                        <h3>Add Nurse Note</h3>
                        <input type="hidden" name="patient_id_note" value="<?php echo $patient['id']; ?>">
                        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query); ?>">
                        <div class="input-group">
                            <label for="note_text">Note:</label>
                            <textarea id="note_text" name="note_text" rows="3" required></textarea>
                        </div>
                        <button type="submit" name="add_nurse_note" class="btn btn-small">Add Note</button>
                    </form>
                    <hr class="divider">
                    <h3>Notes History</h3>
                     <?php if (!empty($progress_notes)): ?>
                        <div class="table-wrapper"><table>
                            <thead><tr><th>Timestamp</th><th>Type</th><th>Note</th><th>Author</th><th>Role</th></tr></thead>
                            <tbody>
                                <?php foreach ($progress_notes as $note): ?>
                                    <tr>
                                        <td data-label="Timestamp"><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($note['created_at']))); ?></td>
                                        <td data-label="Type"><?php echo htmlspecialchars($note['note_type']); ?></td>
                                        <td data-label="Note"><?php echo nl2br(htmlspecialchars($note['note_text'])); ?></td>
                                        <td data-label="Author"><?php echo htmlspecialchars($note['author_username'] ?? 'N/A'); ?></td>
                                        <td data-label="Role"><?php echo ucfirst(htmlspecialchars($note['author_role'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?><p>No progress notes found.</p><?php endif; ?>
                </fieldset>

                 <!-- Section: IV Infusions (View & Start/Stop Forms) -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-tint"></i> IV Infusions</legend>
                     <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="add-iv-form inline-form">
                        <h3>Start New IV Infusion</h3>
                        <input type="hidden" name="patient_id_iv" value="<?php echo $patient['id']; ?>">
                        <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query); ?>">
                         <div class="form-row">
                             <div class="input-group"><label for="fluid_name">Fluid/Medication:*</label><input type="text" id="fluid_name" name="fluid_name" required></div>
                             <div class="input-group"><label for="rate">Rate:</label><input type="text" id="rate" name="rate" placeholder="e.g., 100 ml/hr"></div>
                        </div>
                        <div class="form-row">
                            <div class="input-group"><label for="site">Site:</label><input type="text" id="site" name="site" placeholder="e.g., Left forearm"></div>
                            <div class="input-group"><label for="start_time">Start Time:*</label><input type="datetime-local" id="start_time" name="start_time" value="<?php echo date('Y-m-d\TH:i'); ?>" required></div>
                        </div>
                        <div class="input-group"><label for="iv_notes">Notes:</label><textarea id="iv_notes" name="iv_notes" rows="1"></textarea></div>
                        <button type="submit" name="start_iv" class="btn btn-small">Start IV</button>
                    </form>
                    <hr class="divider">
                    <h3>Infusion History / Active IVs</h3>
                    <?php if (!empty($iv_infusions)): ?>
                         <div class="table-wrapper"><table>
                            <thead><tr><th>Started</th><th>Stopped</th><th>Fluid</th><th>Rate</th><th>Site</th><th>By</th><th>Notes</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($iv_infusions as $iv): ?>
                                    <tr>
                                        <td data-label="Started"><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($iv['start_time']))); ?></td>
                                        <td data-label="Stopped"><?php echo $iv['stop_time'] ? htmlspecialchars(date('Y-m-d H:i', strtotime($iv['stop_time']))) : '<span class="status-active">Ongoing</span>'; ?></td>
                                        <td data-label="Fluid"><?php echo htmlspecialchars($iv['fluid_name']); ?></td>
                                        <td data-label="Rate"><?php echo htmlspecialchars($iv['rate'] ?? '-'); ?></td>
                                        <td data-label="Site"><?php echo htmlspecialchars($iv['site'] ?? '-'); ?></td>
                                        <td data-label="By"><?php echo htmlspecialchars($iv['starter_username']); ?></td>
                                        <td data-label="Notes"><?php echo nl2br(htmlspecialchars($iv['notes'] ?? '-')); ?></td>
                                        <td data-label="Action">
                                            <?php if (!$iv['stop_time']): // Show stop button only if ongoing ?>
                                                <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" style="display:inline;">
                                                    <input type="hidden" name="iv_id_to_stop" value="<?php echo $iv['id']; ?>">
                                                    <input type="hidden" name="patient_id_iv_stop" value="<?php echo $patient['id']; ?>">
                                                     <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query); ?>">
                                                    <label for="stop_time_<?php echo $iv['id']; ?>" class="sr-only">Stop Time</label>
                                                     <input type="datetime-local" id="stop_time_<?php echo $iv['id']; ?>" name="stop_time" value="<?php echo date('Y-m-d\TH:i'); ?>" required style="padding: 4px; font-size: 0.8em;">
                                                    <button type="submit" name="stop_iv" class="btn btn-small btn-delete">Stop IV</button>
                                                </form>
                                            <?php else: echo htmlspecialchars($iv['stopper_username'] ?? 'N/A'); endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?><p>No IV infusion records found.</p><?php endif; ?>
                 </fieldset>

                 <!-- Section: Intake & Output (View & Add Form) -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-balance-scale"></i> Intake & Output</legend>
                     <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]); ?>" method="POST" class="add-io-form inline-form">
                        <h3>Record Intake / Output</h3>
                        <input type="hidden" name="patient_id_io" value="<?php echo $patient['id']; ?>">
                         <input type="hidden" name="search_query" value="<?php echo htmlspecialchars($search_query); ?>">
                         <div class="form-row">
                             <div class="input-group"><label for="shift_date">Date:*</label><input type="date" id="shift_date" name="shift_date" value="<?php echo date('Y-m-d'); ?>" required></div>
                             <div class="input-group"><label for="shift_time">Shift:*</label><select id="shift_time" name="shift_time" required><option value="Day">Day</option><option value="Evening">Evening</option><option value="Night">Night</option></select></div>
                             <div class="input-group"><label for="entry_type">Type:*</label><select id="entry_type" name="entry_type" required><option value="Intake">Intake</option><option value="Output">Output</option></select></div>
                        </div>
                        <div class="form-row">
                            <div class="input-group"><label for="source_description">Source/Description:*</label><input type="text" id="source_description" name="source_description" required placeholder="e.g., Oral fluids, Urine, IV NS"></div>
                            <div class="input-group"><label for="volume_ml">Volume (ml):*</label><input type="number" id="volume_ml" name="volume_ml" min="0" required></div>
                        </div>
                        <button type="submit" name="add_io_entry" class="btn btn-small">Record I&O</button>
                    </form>
                    <hr class="divider">
                    <h3>Shift History</h3>
                    <?php if (!empty($intake_output)): ?>
                        <div class="table-wrapper"><table>
                             <thead><tr><th>Time</th><th>Shift</th><th>Type</th><th>Source</th><th>Volume (ml)</th><th>By</th></tr></thead>
                             <tbody>
                                <?php foreach ($intake_output as $io): ?>
                                    <tr>
                                        <td data-label="Time"><?php echo htmlspecialchars(date('H:i', strtotime($io['recorded_at']))); ?></td>
                                        <td data-label="Shift"><?php echo htmlspecialchars($io['shift_date']) . ' ' . htmlspecialchars($io['shift_time']); ?></td>
                                        <td data-label="Type"><?php echo htmlspecialchars($io['entry_type']); ?></td>
                                        <td data-label="Source"><?php echo htmlspecialchars($io['source_description']); ?></td>
                                        <td data-label="Volume"><?php echo htmlspecialchars($io['volume_ml']); ?></td>
                                        <td data-label="By"><?php echo htmlspecialchars($io['recorder_username']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?><p>No Intake & Output records found.</p><?php endif; ?>
                </fieldset>

                <!-- Section: Lab Results -->
                <fieldset class="chart-section">
                    <legend><i class="fas fa-vial"></i> Laboratory Results</legend>
                     <?php if (!empty($lab_results)): ?>
                        <div class="table-wrapper"><table>
                            <thead><tr><th>Date</th><th>Test</th><th>Result</th><th>Units</th><th>Ref. Range</th><th>Status</th><th>Notes</th></tr></thead>
                             <tbody>
                                <?php foreach ($lab_results as $lab): ?>
                                    <tr>
                                        <td data-label="Date"><?php echo htmlspecialchars($lab['result_datetime'] ? date('Y-m-d H:i', strtotime($lab['result_datetime'])) : ($lab['collection_datetime'] ? date('Y-m-d H:i', strtotime($lab['collection_datetime'])) : 'N/A')); ?></td>
                                        <td data-label="Test"><?php echo htmlspecialchars($lab['test_name']); ?></td>
                                        <td data-label="Result"><?php echo htmlspecialchars($lab['result_value'] ?? '-'); ?></td>
                                        <td data-label="Units"><?php echo htmlspecialchars($lab['units'] ?? '-'); ?></td>
                                        <td data-label="Range"><?php echo htmlspecialchars($lab['reference_range'] ?? '-'); ?></td>
                                        <td data-label="Status"><?php echo htmlspecialchars($lab['status']); ?></td>
                                        <td data-label="Notes"><?php echo nl2br(htmlspecialchars($lab['notes'] ?? '-')); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?><p>No laboratory results found.</p><?php endif; ?>
                 </fieldset>

                 <!-- Section: Discharge Summary -->
                 <?php if ($discharge_summary): ?>
                 <fieldset class="chart-section">
                    <legend><i class="fas fa-file-export"></i> Discharge Summary</legend>
                    <p><strong>Discharge Date:</strong> <?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($discharge_summary['discharge_date']))); ?></p>
                    <p><strong>Final Diagnosis:</strong> <?php echo nl2br(htmlspecialchars($discharge_summary['final_diagnosis'] ?? 'N/A')); ?></p>
                     <p><strong>Condition:</strong> <?php echo nl2br(htmlspecialchars($discharge_summary['condition_at_discharge'] ?? 'N/A')); ?></p>
                     <p><strong>Instructions:</strong> <?php echo nl2br(htmlspecialchars($discharge_summary['discharge_instructions'] ?? 'N/A')); ?></p>
                     <p><strong>Follow Up:</strong> <?php echo nl2br(htmlspecialchars($discharge_summary['follow_up_details'] ?? 'N/A')); ?></p>
                     <p><strong>Physician:</strong> <?php echo htmlspecialchars($discharge_summary['physician_username']); ?></p>
                 </fieldset>
                <?php endif; ?>

            </div> <!-- /.patient-chart -->
        <?php endif; // End if patient found ?>

    </div> <!-- /.container -->

    <footer>
        <p>&copy; <?php echo date("Y"); ?> RTECES - The Premier Medical Center</p>
    </footer>

    <!-- Include JavaScript files -->
    <script src="nurse_ajax.js"></script>
    <script src="nurse_chart.js"></script>
    <script>
        // Pass vital signs data from PHP to JavaScript for the chart
        const vitalSignsData = <?php echo json_encode($vital_signs); ?>;
        // Check if the chart setup function exists before calling
        if (typeof setupVitalsChart === 'function') {
            setupVitalsChart(vitalSignsData);
        } else {
            console.error("setupVitalsChart function not found. Make sure nurse_chart.js is loaded.");
        }
    </script>
</body>
</html>

