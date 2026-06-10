<?php
// Start session management
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// --- UPDATED SECURITY CHECK ---
// Check if user is logged in
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    header("location: login.php");
    exit;
}
// Check if user is a DOCTOR *OR* an ADMIN
if ($_SESSION["role"] !== 'doctor' && $_SESSION["role"] !== 'admin') {
    header("location: login.php?error=access_denied");
    exit;
}
// --- END UPDATED SECURITY CHECK ---

// Session Timeout Check
$timeout_duration = 1800;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
    session_unset(); session_destroy(); header("location: login.php?timeout=true"); exit;
}
$_SESSION['last_activity'] = time();

// Include database connection and audit function
require_once 'db_setup.php';
require_once 'audit_log_function.php';

// Use the logged-in user's ID, whether they are a doctor or admin
$user_id = $_SESSION["user_id"];
$username = $_SESSION["username"];
$user_role = $_SESSION["role"]; // This will be 'doctor' or 'admin'

$patient = null;
$prescriptions = []; // All prescriptions
$medication_logs = []; // Administered
$vital_signs = [];
$progress_notes = [];
$iv_infusions = [];
$intake_output = [];
$lab_results = [];
$discharge_summary = null;
$message = '';
$search_query = '';
$patient_id = null;
$load_by_nfc_uid = null;

// --- NO POST HANDLING LOGIC HERE ANYMORE ---

// --- Check for NFC UID from URL (passed from login) ---
if (isset($_GET['nfc_uid'])) {
    $load_by_nfc_uid = filter_var(trim($_GET['nfc_uid']), FILTER_SANITIZE_STRING, FILTER_FLAG_NO_ENCODE_QUOTES);
    if (!empty($load_by_nfc_uid)) {
        $search_query = $load_by_nfc_uid; // Use NFC UID as the search query
         $message = "<div class='message info'>Loading patient chart via NFC Tag ID: " . htmlspecialchars($load_by_nfc_uid) . "</div>";
    }
}
// --- Check for Manual Patient Search ---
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
            $patient_id = $patient['id'];

            // --- Fetch Related Data only if patient found ---
            if ($patient_id) {
                // Use the logged-in user's info for the audit log
                log_audit($conn, $user_id, $username, 'VIEW_PATIENT_CHART', 'Patient', $patient_id, "{$user_role} viewed chart for patient {$patient['first_name']} {$patient['last_name']}");

                // Fetch ALL Prescriptions (pending, administered, etc.)
                $sql_presc = "SELECT pr.*, u.username as prescriber_username, u.first_name as doc_fname, u.last_name as doc_lname
                                FROM prescriptions pr
                                JOIN users u ON pr.prescribed_by_doctor_id = u.id
                                WHERE pr.patient_id = ? ORDER BY pr.status ASC, pr.date_prescribed DESC";
                $stmt_presc = $conn->prepare($sql_presc);
                if($stmt_presc){ $stmt_presc->bind_param("i", $patient_id); if($stmt_presc->execute()){ $result_presc = $stmt_presc->get_result(); while ($row = $result_presc->fetch_assoc()) { $prescriptions[] = $row; } } else { throw new Exception("Exec failed (Presc): ".$stmt_presc->error); } $stmt_presc->close(); } else { throw new Exception("Prep failed (Presc): ".$conn->error); }

                // Fetch Medication Logs (MAR)
                $sql_logs = "SELECT ml.*, u.username as nurse_username, u.first_name as nurse_fname, u.last_name as nurse_lname
                               FROM medication_logs ml
                               JOIN users u ON ml.administered_by_nurse_id = u.id
                               WHERE ml.patient_id = ? ORDER BY ml.date_administered DESC LIMIT 50";
                $stmt_logs = $conn->prepare($sql_logs);
                if($stmt_logs){ $stmt_logs->bind_param("i", $patient_id); if($stmt_logs->execute()){ $result_logs = $stmt_logs->get_result(); while ($row = $result_logs->fetch_assoc()) { $medication_logs[] = $row; } } else { throw new Exception("Exec failed (Logs): ".$stmt_logs->error); } $stmt_logs->close(); } else { throw new Exception("Prep failed (Logs): ".$conn->error); }

                // Fetch Vital Signs
                $sql_vitals = "SELECT vs.*, u.username as recorder_username, u.first_name as rec_fname, u.last_name as rec_lname
                                FROM vital_signs vs
                                JOIN users u ON vs.recorded_by_user_id = u.id
                                WHERE vs.patient_id = ? ORDER BY vs.recorded_at DESC LIMIT 20";
                $stmt_vitals = $conn->prepare($sql_vitals);
                if($stmt_vitals){ $stmt_vitals->bind_param("i", $patient_id); if($stmt_vitals->execute()){ $result_vitals = $stmt_vitals->get_result(); while ($row = $result_vitals->fetch_assoc()) { $vital_signs[] = $row; } } else { throw new Exception("Exec failed (Vitals): ".$stmt_vitals->error); } $stmt_vitals->close(); } else { throw new Exception("Prep failed (Vitals): ".$conn->error); }

                // Fetch Progress Notes
                $sql_notes = "SELECT pn.*, u.username as author_username, u.role as author_role, u.first_name as author_fname, u.last_name as author_lname
                                FROM progress_notes pn
                                JOIN users u ON pn.created_by_user_id = u.id
                                WHERE pn.patient_id = ? ORDER BY pn.created_at DESC LIMIT 30";
                $stmt_notes = $conn->prepare($sql_notes);
                if($stmt_notes){ $stmt_notes->bind_param("i", $patient_id); if($stmt_notes->execute()){ $result_notes = $stmt_notes->get_result(); while ($row = $result_notes->fetch_assoc()) { $progress_notes[] = $row; } } else { throw new Exception("Exec failed (Notes): ".$stmt_notes->error); } $stmt_notes->close(); } else { throw new Exception("Prep failed (Notes): ".$conn->error); }

                // Fetch IV Infusions
                $sql_iv = "SELECT iv.*, u_start.username as starter_username, u_stop.username as stopper_username,
                                  iv.fluid_name, iv.rate, iv.site
                             FROM iv_infusions iv
                             JOIN users u_start ON iv.started_by_user_id = u_start.id
                             LEFT JOIN users u_stop ON iv.stopped_by_user_id = u_stop.id
                             WHERE iv.patient_id = ? ORDER BY iv.start_time DESC LIMIT 15";
                $stmt_iv = $conn->prepare($sql_iv);
                if($stmt_iv){ $stmt_iv->bind_param("i", $patient_id); if($stmt_iv->execute()){ $result_iv = $stmt_iv->get_result(); while ($row = $result_iv->fetch_assoc()) { $iv_infusions[] = $row; } } else { throw new Exception("Exec failed (IV): ".$stmt_iv->error); } $stmt_iv->close(); } else { throw new Exception("Prep failed (IV): ".$conn->error); }

                // Fetch Intake/Output
                $sql_io = "SELECT io.*, u.username as recorder_username, io.entry_type
                             FROM intake_output io
                             JOIN users u ON io.recorded_by_user_id = u.id
                             WHERE io.patient_id = ? ORDER BY io.shift_date DESC, FIELD(io.shift_time, 'Night', 'Evening', 'Day'), io.recorded_at DESC LIMIT 30";
                $stmt_io = $conn->prepare($sql_io);
                if($stmt_io){ $stmt_io->bind_param("i", $patient_id); if($stmt_io->execute()){ $result_io = $stmt_io->get_result(); while ($row = $result_io->fetch_assoc()) { $intake_output[] = $row; } } else { throw new Exception("Exec failed (I&O): ".$stmt_io->error); } $stmt_io->close(); } else { throw new Exception("Prep failed (I&O): ".$conn->error); }

                // Fetch Lab Results
                $sql_labs = "SELECT * FROM lab_results WHERE patient_id = ? ORDER BY result_datetime DESC, collection_datetime DESC LIMIT 30";
                $stmt_labs = $conn->prepare($sql_labs);
                if($stmt_labs){ $stmt_labs->bind_param("i", $patient_id); if($stmt_labs->execute()){ $result_labs = $stmt_labs->get_result(); while ($row = $result_labs->fetch_assoc()) { $lab_results[] = $row; } } else { throw new Exception("Exec failed (Labs): ".$stmt_labs->error); } $stmt_labs->close(); } else { throw new Exception("Prep failed (Labs): ".$conn->error); }

                 // Fetch Discharge Summary
                $sql_discharge = "SELECT ds.*, u.username as physician_username
                                    FROM discharge_summaries ds
                                    JOIN users u ON ds.physician_id = u.id
                                    WHERE ds.patient_id = ? ORDER BY ds.discharge_date DESC LIMIT 1";
                $stmt_discharge = $conn->prepare($sql_discharge);
                if($stmt_discharge){ $stmt_discharge->bind_param("i", $patient_id); if($stmt_discharge->execute()){ $result_discharge = $stmt_discharge->get_result(); if ($result_discharge->num_rows > 0) { $discharge_summary = $result_discharge->fetch_assoc(); } } else { throw new Exception("Exec failed (Discharge): ".$stmt_discharge->error); } $stmt_discharge->close(); } else { throw new Exception("Prep failed (Discharge): ".$conn->error); }
            } // end if($patient_id)

        } else {
            if ($load_by_nfc_uid !== null) {
                $message .= "<div class='message error'>No patient found with NFC Tag ID: " . htmlspecialchars($load_by_nfc_uid) . ".</div>";
            } else {
                $message .= "<div class='message'>No patients found matching criteria.</div>";
            }
        }
        $stmt_patient->close();

    } catch (Exception $e) {
        $message .= "<div class='message error'>An error occurred: " . htmlspecialchars($e->getMessage()) . "</div>";
        error_log("Doctor Dashboard Error: " . $e->getMessage());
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
    
    <title>
        <?php 
            if ($user_role === 'admin') {
                echo "Admin View - Patient Chart";
            } else {
                echo "Doctor Dashboard - RTECES";
            }
        ?>
    </title>

    <link rel="stylesheet" href="style.css">
     <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
     <script src="https://cdn.jsdelivr.net/npm/chart.js"></script> <!-- Chart.js Library -->
     <style>
        /* --- Styles for AJAX Toast Message --- */
        #toast-container {
            position: fixed;
            top: 20px;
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

        @media (max-width: 768px) {
            .header-content { align-items: center; }
            .header-title { font-size: 1.3em; }
            .user-info { justify-content: flex-end; gap: 8px; }
             .user-info span, .user-info a:not(.btn-logout) { font-size: 0.8em; }
             .user-info .btn-logout { font-size: 0.7em; padding: 5px 10px; }
            .dashboard-subtitle { font-size: 1em; text-align: left; padding-top: 8px; }
            .container { padding: 10px; }
            .chart-container {
                position: relative; 
                height: 300px; 
                width: 100%;
            }
        }
        @media (max-width: 480px) {
            .header-title { font-size: 1.2em; }
            .user-info { gap: 5px; }
             .user-info span, .user-info a:not(.btn-logout) { font-size: 0.7em; }
        }

        /* -------------------------------------------
        --- Print Modal Styles ---
        -------------------------------------------
        */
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
        .modal-header h3 {
            margin: 0;
        }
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
        .modal-body label:hover {
            background-color: #f4f4f4;
        }
        .modal-footer {
            border-top: 1px solid #eee;
            padding-top: 15px;
            margin-top: 15px;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }
        
        /* -------------------------------------------
        --- Print-Specific Styles (CORRECTED) ---
        -------------------------------------------
        */
        .no-print { /* Class to hide elements from printing */
             /* Styles here will be overridden by @media print */
        }

        @media print {
            /* Hide elements we NEVER want to print */
            .no-print,
            .main-header,
            .search-container,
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
            .modal-backdrop {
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
            body {
                margin: 0;
                padding: 0;
            }

            /* Add a page break after each section */
            .printable-section {
                page-break-after: always;
            }
            /* Try to avoid breaking fieldsets mid-way */
            fieldset.printable-section {
                page-break-inside: avoid;
            }
            
            /* Ensure table rows are displayed correctly */
            table, thead, tbody, tr {
                display: table !important; /* Use table display properties */
                width: 100% !important;
                border-collapse: collapse;
            }
            tr {
                 page-break-inside: avoid;
            }
            th, td {
                display: table-cell !important;
                border: 1px solid #ccc;
                padding: 5px;
            }
            /* Hide mobile labels */
            td::before {
                display: none !important;
            }
            
            /* Ensure the legend of the printed section is visible */
            .printable-section > legend {
                display: block !important;
                font-size: 1.2em;
                font-weight: bold;
                margin-bottom: 10px;
            }

            /* Hide the patient title by default */
            .printable-section-title {
                display: none !important;
            }
        }
     </style>
</head>
<body>
     <header class="main-header no-print">
        <div class="header-content">
            <h1 class="header-title">RTECES</h1>
            <div class="user-info">
                <!-- UPDATED: Show correct title based on role -->
                <span>Welcome, <?php echo htmlspecialchars($username); ?> (<?php echo ucfirst($user_role); ?>)</span>
                
                <!-- NEW: Show "Back to Admin" link ONLY if user is an admin -->
                <?php if ($user_role === 'admin'): ?>
                    | <a href="admin_dashboard.php" style="font-weight: bold; color: #fff; background: #556799; padding: 5px 8px; border-radius: 4px;">&laquo; Back to Admin Dashboard</a>
                <?php endif; ?>

                 | <a href="profile.php">My Profile</a>
                | <a href="logout.php" class="btn btn-logout">Logout</a>
            </div>
        </div>
        <!-- UPDATED: Show correct subtitle based on role -->
        <div class="dashboard-subtitle">
            <?php 
                if ($user_role === 'admin') {
                    echo "Administrator View - Patient Chart";
                } else {
                    echo "Doctor Dashboard";
                }
            ?>
        </div>
    </header>

     <div class="container">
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
                 <fieldset class="chart-section" id="demographics-wrapper"> <!-- Made printable -->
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

                 <!-- Section: Vital Signs -->
                <fieldset class="chart-section" id="vitals-wrapper">
                    <legend><i class="fas fa-heartbeat"></i> Vital Signs</legend>
                     <!-- Vitals Chart -->
                     <div class="chart-container">
                        <canvas id="vitalsChart"></canvas>
                     </div>
                     <hr class="divider">
                     <h3>Recent Vitals History</h3>
                    <div id="vitals-history-table">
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
                    <?php else: ?><p id="no-vitals-msg">No recent vital signs recorded.</p><?php endif; ?>
                    </div>
                 </fieldset>

                <!-- Section: Prescriptions (View All & Add New) -->
                <fieldset class="chart-section" id="prescriptions-wrapper">
                    <legend><i class="fas fa-file-prescription"></i> Prescriptions (Orders)</legend>
                    
                    <!-- UPDATED: Hide form if user is an Admin -->
                    <?php if ($user_role === 'doctor'): ?>
                    <form action="api/api_add_prescription.php" method="POST" class="ajax-form add-prescription-form no-print" id="add-prescription-form">
                        <h3>Add New Prescription</h3>
                        <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
                        <input type="hidden" name="doctor_id" value="<?php echo $user_id; ?>">
                        <div class="form-row">
                            <div class="input-group"><label for="medication_name">Medication Name:*</label><input type="text" id="medication_name" name="medication_name" required></div>
                            <div class="input-group"><label for="dosage">Dosage:*</label><input type="text" id="dosage" name="dosage" required placeholder="e.g., 10mg"></div>
                        </div>
                        <div class="form-row">
                             <div class="input-group"><label for="route">Route:*</label><input type="text" id="route" name="route" placeholder="e.g., PO, IV" required></div>
                            <div class="input-group"><label for="frequency">Frequency:*</label><input type="text" id="frequency" name="frequency" placeholder="e.g., BID, Q6H" required></div>
                        </div>
                        <div class="input-group"><label for="instructions">Instructions (Optional):</label><textarea id="instructions" name="instructions" rows="2"></textarea></div>
                        <button type="submit" class="btn">Add Prescription</button>
                    </form>
                    <hr class="divider no-print">
                    <?php endif; ?>
                    
                    <h3>Prescription History</h3>
                    <div id="prescription-list"> <!-- Wrapper for AJAX updates -->
                    <?php if (!empty($prescriptions)): ?>
                        <div class="table-wrapper">
                        <table>
                            <thead><tr><th>Prescribed</th><th>Medication</th><th>Dosage</th><th>Route</th><th>Freq.</th><th>Instructions</th><th>Status</th><th>Prescriber</th></tr></thead>
                            <tbody>
                                <?php foreach ($prescriptions as $presc): ?>
                                    <tr class="status-row-<?php echo htmlspecialchars($presc['status']); ?>">
                                        <td data-label="Prescribed"><?php echo date('m-d-Y h:i A', strtotime($presc['date_prescribed'])); ?></td>
                                        <td data-label="Medication"><?php echo htmlspecialchars($presc['medication_name']); ?></td>
                                        <td data-label="Dosage"><?php echo htmlspecialchars($presc['dosage']); ?></td>
                                        <td data-label="Route"><?php echo htmlspecialchars($presc['route'] ?? '-'); ?></td>
                                        <td data-label="Frequency"><?php echo htmlspecialchars($presc['frequency'] ?? '-'); ?></td>
                                        <td data-label="Instructions"><?php echo nl2br(htmlspecialchars($presc['instructions'] ?? '-')); ?></td>
                                        <td data-label="Status" class="status-<?php echo htmlspecialchars($presc['status']); ?>"><?php echo ucfirst(htmlspecialchars($presc['status'])); ?></td>
                                        <td data-label="Prescriber"><?php echo htmlspecialchars(($presc['doc_fname'] ?? '') . ' ' . ($presc['doc_lname'] ?? $presc['prescriber_username'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                    <?php else: ?>
                        <p id="no-prescriptions-msg">No prescriptions found for this patient.</p>
                    <?php endif; ?>
                    </div> <!-- /#prescription-list -->
                </fieldset>

                <!-- Section: Administered Medication Logs -->
                <fieldset class="chart-section" id="administered-mar-wrapper">
                    <legend><i class="fas fa-history"></i> Medication Administration History (MAR)</legend>
                     <div id="med-logs-list">
                       <?php if (!empty($medication_logs)): ?>
                            <div class="table-wrapper">
                            <table>
                                 <thead><tr><th>Administered At</th><th>Medication</th><th>Dosage</th><th>Route</th><th>Administered By</th><th>Notes</th></tr></thead>
                                <tbody>
                                    <?php foreach ($medication_logs as $log): ?>
                                        <tr>
                                            <td data-label="Administered At"><?php echo date('m-d-Y h:i A', strtotime($log['date_administered'])); ?></td>
                                            <td data-label="Medication"><?php echo htmlspecialchars($log['medication_name']); ?></td>
                                            <td data-label="Dosage"><?php echo htmlspecialchars($log['dosage']); ?></td>
                                            <td data-label="Route"><?php echo htmlspecialchars($log['route'] ?? '-'); ?></td>
                                            <td data-label="Administered By"><?php echo htmlspecialchars(($log['nurse_fname'] ?? '') . ' ' . ($log['nurse_lname'] ?? $log['nurse_username'])); ?></td>
                                            <td data-label="Notes"><?php echo nl2br(htmlspecialchars($log['notes'] ?? '-')); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            </div>
                        <?php else: ?><p id="no-med-logs-msg">No medication administration history found.</p><?php endif; ?>
                     </div>
                 </fieldset>

                <!-- Section: Progress Notes (View All & Add New) -->
                 <fieldset class="chart-section" id="notes-wrapper">
                    <legend><i class="fas fa-notes-medical"></i> Progress Notes & Orders</legend>
                       
                       <!-- UPDATED: Hide form if user is an Admin -->
                        <?php if ($user_role === 'doctor'): ?>
                       <form action="api/api_add_doctor_note.php" method="POST" class="ajax-form add-note-form no-print" id="form-doctor-note">
                             <h3>Add New Note/Order</h3>
                             <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
                             <input type="hidden" name="doctor_id" value="<?php echo $user_id; ?>">
                             <div class="form-row">
                                 <div class="input-group">
                                     <label for="note_type">Note Type:</label>
                                     <select id="note_type" name="note_type" required>
                                         <option value="Doctor Note" selected>Doctor Note</option>
                                         <option value="Doctor Order">Doctor Order</option>
                                     </select>
                                 </div>
                             </div>
                             <div class="input-group">
                                 <label for="note_text">Note / Order Text:</label>
                                 <textarea id="note_text" name="note_text" rows="4" required></textarea>
                             </div>
                             <button type="submit" name="add_progress_note" class="btn">Add Note/Order</button>
                       </form>
                       <hr class="divider no-print">
                       <?php endif; ?>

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
                        <?php else: ?><p id="no-progress-notes-msg">No progress notes found.</p><?php endif; ?>
                       </div>
                 </fieldset>

                <!-- Section: IV Infusions -->
                <fieldset class="chart-section" id="iv-wrapper">
                    <legend><i class="fas fa-tint"></i> IV Infusions</legend>
                    <h3 class="no-print">IV History</h3>
                    <div id="iv-history-list">
                    <?php if (!empty($iv_infusions)): ?>
                        <div class="table-wrapper">
                        <table>
                            <thead><tr><th>Start Time</th><th>Fluid</th><th>Rate</th><th>Site</th><th>Started By</th><th>Stop Time</th><th>Stopped By</th></tr></thead>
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
                                        <?php else: ?>
                                            <td data-label="Stop Time"><?php echo date('m-d-Y h:i A', strtotime($iv['stop_time'])); ?></td>
                                            <td data-label="Stopped By"><?php echo htmlspecialchars($iv['stopper_username'] ?? 'N/A'); ?></td>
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

                <!-- Section: Intake & Output (I&O) -->
                <fieldset class="chart-section" id="io-wrapper">
                    <legend><i class="fas fa-balance-scale"></i> Intake & Output (I&O)</legend>
                    <h3>I&O History</h3>
                    <div id="io-history-list">
                    <?php if (!empty($intake_output)): ?>
                        <div class="table-wrapper">
                        <table>
                            <thead><tr><th>Date</th><th>Shift</th><th>Type</th><th>Volume (ml)</th><th>Recorded At</th><th>By</th></tr></thead>
                            <tbody>
                                <?php foreach ($intake_output as $io): ?>
                                    <tr class="io-type-<?php echo strtolower(htmlspecialchars($io['entry_type'] ?? '')); ?>">
                                        <td data-label="Date"><?php echo htmlspecialchars($io['shift_date']); ?></td>
                                        <td data-label="Shift"><?php echo htmlspecialchars($io['shift_time']); ?></td>
                                        <td data-label="Type"><?php echo htmlspecialchars($io['entry_type'] ?? '-'); ?></td>
                                        <td data-label="Volume (ml)"><?php echo htmlspecialchars($io['volume_ml']); ?></td>
                                        <td data-label="Recorded At"><?php echo date('m-d-Y h:i A', strtotime($io['recorded_at'])); ?></td>
                                        <td data-label="By"><?php echo htmlspecialchars($io['recorder_username']); ?></td>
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
                <fieldset class="chart-section" id="labs-wrapper">
                    <legend><i class="fas fa-vial"></i> Lab Results</legend>
                    
                    <!-- UPDATED: Hide form if user is an Admin -->
                    <?php if ($user_role === 'doctor'): ?>
                    <form action="api/api_add_lab_order.php" method="POST" class="ajax-form add-note-form no-print" id="form-add-lab">
                        <h3>Order New Lab Test</h3>
                        <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
                        <div class="form-row">
                            <div class="input-group">
                                <label for="test_name">Test Name:</label>
                                <input type="text" id="test_name" name="test_name" required>
                            </div>
                            <div class="input-group">
                                <label for="collection_datetime">Collection Time:</label>
                                <input type="datetime-local" id="collection_datetime" name="collection_datetime" value="<?php echo date('Y-m-d\TH:i'); ?>" required>
                            </div>
                        </div>
                        <button type="submit" name="add_lab_order" class="btn">Order Lab</button>
                    </form>
                    <hr class="divider no-print">
                    <?php endif; ?>

                    <h3>Lab History</h3>
                    <div id="lab-results-list">
                    <?php if (!empty($lab_results)): ?>
                        <div class="table-wrapper">
                        <table>
                            <thead><tr><th>Collected</th><th>Resulted</th><th>Test Name</th><th>Result</th><th>Reference Range</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($lab_results as $lab): ?>
                                    <tr>
                                        <td data-label="Collected"><?php echo $lab['collection_datetime'] ? date('m-d-Y h:i A', strtotime($lab['collection_datetime'])) : 'N/A'; ?></td>
                                        <td data-label="Resulted"><?php echo $lab['result_datetime'] ? date('m-d-Y h:i A', strtotime($lab['result_datetime'])) : 'N/A'; ?></td>
                                        <td data-label="Test Name"><strong><?php echo htmlspecialchars($lab['test_name']); ?></strong></td>
                                        <td data-label="Result"><?php echo htmlspecialchars($lab['result_value'] ?? '-'); ?> <?php echo htmlspecialchars($lab['units'] ?? ''); ?></td>
                                        <td data-label="Reference Range"><?php echo htmlspecialchars($lab['reference_range'] ?? '-'); ?></td>
                                        <td data-label="Status" class="status-<?php echo strtolower(htmlspecialchars($lab['status'])); ?>"><?php echo htmlspecialchars($lab['status']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                    <?php else: ?>
                        <p id="no-lab-results-msg">No lab results found.</p>
                    <?php endif; ?>
                    </div>
                </fieldset>

                <!-- Section: Discharge Summary -->
                <fieldset class="chart-section" id="discharge-wrapper">
                    <legend><i class="fas fa-file-medical-alt"></i> Discharge Summary</legend>
                    
                    <div id="discharge-summary-display">
                    <?php if ($discharge_summary): ?>
                        <p><strong>Discharge Date:</strong> <?php echo date('m-d-Y h:i A', strtotime($discharge_summary['discharge_date'])); ?></p>
                        <p><strong>Physician:</strong> <?php echo htmlspecialchars($discharge_summary['physician_username']); ?></p>
                        <hr>
                        <h4>Final Diagnosis / Hospital Course:</h4>
                        <p><?php echo nl2br(htmlspecialchars($discharge_summary['final_diagnosis'])); ?></p>
                        <h4>Condition at Discharge:</h4>
                        <p><?php echo nl2br(htmlspecialchars($discharge_summary['condition_at_discharge'])); ?></p>
                        <h4>Discharge Instructions / Medications:</h4>
                        <p><?php echo nl2br(htmlspecialchars($discharge_summary['discharge_instructions'])); ?></p>
                        <h4>Follow-up Details:</h4>
                        <p><?php echo nl2br(htmlspecialchars($discharge_summary['follow_up_details'])); ?></p>
                    
                    <?php else: ?>
                        <p id="no-discharge-summary-msg" class="no-print">No discharge summary on file. <?php if ($user_role === 'doctor') echo "You can create one below."; ?></p>
                        
                        <!-- UPDATED: Hide form if user is an Admin -->
                        <?php if ($user_role === 'doctor'): ?>
                        <form action="api/api_create_discharge_summary.php" method="POST" class="ajax-form add-note-form no-print" id="form-discharge-summary">
                            <h3>Create Discharge Summary</h3>
                            <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
                            <input type="hidden" name="physician_id" value="<?php echo $user_id; ?>">
                            
                            <div class="input-group">
                                <label for="reason_for_admission">Reason for Admission / Final Diagnosis:</label>
                                <textarea id="reason_for_admission" name="reason_for_admission" rows="3" required><?php echo htmlspecialchars($patient['admitting_diagnosis'] ?? ''); ?></textarea>
                            </div>
                            <div class="input-group">
                                <label for="hospital_course">Brief Hospital Course:</label>
                                <textarea id="hospital_course" name="hospital_course" rows="5" required></textarea>
                            </div>
                            <div class="input-group">
                                <label for="discharge_condition">Condition at Discharge:</label>
                                <textarea id="discharge_condition" name="discharge_condition" rows="2" required></textarea>
                            </div>
                            <div class="input-group">
                                <label for="discharge_medications">Discharge Medications & Instructions:</label>
                                <textarea id="discharge_medications" name="discharge_medications" rows="4" required></textarea>
                            </div>
                            <div class="input-group">
                                <label for="follow_up_instructions">Follow-up Instructions:</label>
                                <textarea id="follow_up_instructions" name="follow_up_instructions" rows="3" required></textarea>
                            </div>
                            
                            <button type="submit" name="create_discharge_summary" class="btn">Save Discharge Summary</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                    </div>
                </fieldset>

            </div>
        <?php else: ?>
            <?php if (empty($search_query) && empty($message)): ?>
                <div class="message info no-print">Please search for a patient to load their chart.</div>
            <?php endif; ?>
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
                <label><input type="checkbox" class="print-opt" value="prescriptions-wrapper"> Prescription History</label>
                <label><input type="checkbox" class="print-opt" value="administered-mar-wrapper"> Medication Administration History</label>
                <label><input type="checkbox" class="print-opt" value="notes-wrapper"> Progress Notes & Orders</label>
                <label><input type="checkbox" class="print-opt" value="iv-wrapper"> IV Infusions</label>
                <label><input type="checkbox" class="print-opt" value="io-wrapper"> Intake & Output (I&O)</label>
                <label><input type="checkbox" class="print-opt" value="labs-wrapper"> Lab Results</label>
                <label><input type="checkbox" class="print-opt" value="discharge-wrapper"> Discharge Summary</label>
                
                <!-- NEW: Error message placeholder -->
                <p id="print-modal-error" style="color: red; display: none; margin-top: 10px;">Please select at least one section.</p>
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
            const printModalBackdrop = document.getElementById('print-modal-backdrop');
            const openModalBtn = document.getElementById('open-print-modal-btn');
            const closeModalBtn = document.getElementById('print-modal-close');
            const cancelModalBtn = document.getElementById('print-modal-cancel');
            const submitPrintBtn = document.getElementById('print-modal-submit');
            const selectAllCheckbox = document.getElementById('print-select-all');
            const allOptionCheckboxes = document.querySelectorAll('.print-opt');
            const patientTitle = document.querySelector('.printable-section-title');
            const printErrorEl = document.getElementById('print-modal-error'); // Get error element

            if (openModalBtn) {
                openModalBtn.addEventListener('click', function() {
                    printErrorEl.style.display = 'none'; // Hide error on open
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

                    // Reset error message
                    if(printErrorEl) printErrorEl.style.display = 'none';

                    if (selectedSectionIds.length === 0) {
                        if(printErrorEl) printErrorEl.style.display = 'block'; // NEW
                        return; // Stop execution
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
    
    <!-- Vitals Chart Script -->
    <script>
        <?php if ($patient && !empty($vital_signs)): ?>
        document.addEventListener('DOMContentLoaded', function() {
            // Data for the chart
            const labels = [<?php foreach (array_reverse($vital_signs) as $vital) { echo "'" . date('m-d H:i', strtotime($vital['recorded_at'])) . "',"; } ?>];
            const bpSystolic = [<?php foreach (array_reverse($vital_signs) as $vital) { $bp = explode('/', $vital['blood_pressure']); echo (isset($bp[0]) && is_numeric($bp[0])) ? $bp[0] : 'null'; echo ","; } ?>];
            const bpDiastolic = [<?php foreach (array_reverse($vital_signs) as $vital) { $bp = explode('/', $vital['blood_pressure']); echo (isset($bp[1]) && is_numeric($bp[1])) ? $bp[1] : 'null'; echo ","; } ?>];
            const heartRate = [<?php foreach (array_reverse($vital_signs) as $vital) { echo $vital['heart_rate'] ?? 'null'; echo ","; } ?>];
            const temperature = [<?php foreach (array_reverse($vital_signs) as $vital) { echo $vital['temperature'] ?? 'null'; echo ","; } ?>];
            
            const ctx = document.getElementById('vitalsChart');
            
            if (ctx) {
                new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: labels,
                        datasets: [
                            {
                                label: 'BP Systolic',
                                data: bpSystolic,
                                borderColor: 'rgba(255, 99, 132, 1)',
                                backgroundColor: 'rgba(255, 99, 132, 0.2)',
                                yAxisID: 'yBP',
                            },
                            {
                                label: 'BP Diastolic',
                                data: bpDiastolic,
                                borderColor: 'rgba(255, 159, 64, 1)',
                                backgroundColor: 'rgba(255, 159, 64, 0.2)',
                                yAxisID: 'yBP',
                            },
                            {
                                label: 'Heart Rate (bpm)',
                                data: heartRate,
                                borderColor: 'rgba(54, 162, 235, 1)',
                                backgroundColor: 'rgba(54, 162, 235, 0.2)',
                                yAxisID: 'yHR',
                            },
                            {
                                label: 'Temperature (°C)',
                                data: temperature,
                                borderColor: 'rgba(75, 192, 192, 1)',
                                backgroundColor: 'rgba(75, 192, 192, 0.2)',
                                yAxisID: 'yTemp',
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false,
                        },
                        scales: {
                            yBP: {
                                type: 'linear',
                                display: true,
                                position: 'left',
                                title: { display: true, text: 'Blood Pressure (mmHg)' }
                            },
                            yHR: {
                                type: 'linear',
                                display: true,
                                position: 'right',
                                title: { display: true, text: 'Heart Rate (bpm)' },
                                grid: { drawOnChartArea: false }
                            },
                            yTemp: {
                                type: 'linear',
                                display: true,
                                position: 'right',
                                title: { display: true, text: 'Temp (°C)' },
                                grid: { drawOnChartArea: false },
                                suggestedMin: 35,
                                suggestedMax: 41
                            }
                        }
                    }
                });
            }
        });
        <?php endif; ?>
    </script>

</body>
</html>