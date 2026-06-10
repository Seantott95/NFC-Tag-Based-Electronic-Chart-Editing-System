<?php
// --- Combined Database Connection & Initialization Script ---
// This file connects to the DB, creates tables if needed, and inserts defaults if needed.
// (Version with Secure Hashed Passwords and NFC UID field)

// --- Database Configuration ---
$servername = "localhost";
$username = "root";       // <-- IMPORTANT: Change if needed
$password = "";           // <-- IMPORTANT: Change if needed
$dbname = "rteces_web_db"; // Database name

// --- Establish Initial Connection (without selecting DB first) ---
$conn = new mysqli($servername, $username, $password);

// Check connection stability
if ($conn->connect_error) {
    error_log("Database Connection Failed: " . $conn->connect_error);
    die("Critical Error: Unable to connect to the database server.");
}
if (!$conn->set_charset("utf8mb4")) { error_log("Error loading character set utf8mb4: " . $conn->error); }

// --- Create/Select Database ---
$sql_create_db = "CREATE DATABASE IF NOT EXISTS `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
$conn->query($sql_create_db);
if (!$conn->select_db($dbname)) { die("Critical Error: Unable to select the application database."); }

// --- Define Table Creation SQL Statements (IF NOT EXISTS) ---

// Users Table (Includes reset tokens, remember tokens, etc.)
$sql_create_users_table = "CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL COMMENT 'Stores securely hashed passwords',
    `role` ENUM('nurse', 'doctor', 'admin') NOT NULL,
    `first_name` VARCHAR(100) DEFAULT NULL,
    `last_name` VARCHAR(100) DEFAULT NULL,
    `employee_id` VARCHAR(50) DEFAULT NULL UNIQUE,
    `department` VARCHAR(100) DEFAULT NULL,
    `contact_number` VARCHAR(50) DEFAULT NULL,
    `email` VARCHAR(100) DEFAULT NULL UNIQUE,
    `license_number` VARCHAR(100) DEFAULT NULL,
    `specialty` VARCHAR(100) DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_login` TIMESTAMP NULL DEFAULT NULL,
    `reset_token` VARCHAR(64) DEFAULT NULL,
    `reset_expires` TIMESTAMP NULL DEFAULT NULL,
    `remember_token` VARCHAR(64) DEFAULT NULL,
    `remember_expires` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `reset_token_index` (`reset_token`),
    KEY `remember_token_index` (`remember_token`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";

// Patients Table (NOW INCLUDES nfc_uid)
$sql_create_patients_table = "CREATE TABLE IF NOT EXISTS `patients` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `nfc_uid` VARCHAR(50) DEFAULT NULL UNIQUE COMMENT 'Unique ID written to the NTAG 215 tag (e.g., PATIENT_JSMITH_001)',
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `date_of_birth` DATE NULL,
    `gender` ENUM('Male','Female','Other') DEFAULT NULL,
    `address` TEXT NULL,
    `phone_number` VARCHAR(20) NULL,
    `emergency_contact_name` VARCHAR(100) NULL,
    `emergency_contact_phone` VARCHAR(20) NULL,
    `date_admitted` DATETIME NULL,
    `admitting_diagnosis` TEXT NULL,
    `assigned_doctor_id` INT NULL,
    `allergies` TEXT NULL,
    `medical_history` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_assigned_doctor` FOREIGN KEY (`assigned_doctor_id`) REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";

// (Other tables: vitals, prescriptions, logs, notes, iv, i&o, labs, discharge, audit... remain the same)
$sql_create_vitals_table = "CREATE TABLE IF NOT EXISTS `vital_signs` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `recorded_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `recorded_by_user_id` INT NOT NULL, `blood_pressure` VARCHAR(20) NULL, `heart_rate` INT NULL, `temperature` DECIMAL(4,1) NULL, `respiratory_rate` INT NULL, `oxygen_saturation` INT NULL, `pain_scale` TINYINT NULL, CONSTRAINT `fk_vitals_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_vitals_recorder` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_prescriptions_table = "CREATE TABLE IF NOT EXISTS `prescriptions` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `medication_name` VARCHAR(255) NOT NULL, `dosage` VARCHAR(100) NOT NULL, `route` VARCHAR(50) NULL, `frequency` VARCHAR(100) NULL, `instructions` TEXT NULL, `prescribed_by_doctor_id` INT NOT NULL, `date_prescribed` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `status` ENUM('pending','administered','cancelled','discontinued') DEFAULT 'pending', CONSTRAINT `fk_prescription_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_prescribing_doctor` FOREIGN KEY (`prescribed_by_doctor_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_medication_logs_table = "CREATE TABLE IF NOT EXISTS `medication_logs` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `prescription_id` INT NULL, `medication_name` VARCHAR(255) NOT NULL, `dosage` VARCHAR(100) NOT NULL, `route` VARCHAR(50) NULL, `administered_by_nurse_id` INT NOT NULL, `date_administered` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `notes` TEXT NULL, CONSTRAINT `fk_log_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_administering_nurse` FOREIGN KEY (`administered_by_nurse_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE, CONSTRAINT `fk_log_prescription` FOREIGN KEY (`prescription_id`) REFERENCES `prescriptions`(`id`) ON DELETE SET NULL ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_progress_notes_table = "CREATE TABLE IF NOT EXISTS `progress_notes` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `note_type` ENUM('Doctor Order','Doctor Note','Nurse Note') NOT NULL, `note_text` TEXT NOT NULL, `created_by_user_id` INT NOT NULL, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT `fk_note_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_note_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_iv_infusions_table = "CREATE TABLE IF NOT EXISTS `iv_infusions` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `fluid_name` VARCHAR(255) NOT NULL, `rate` VARCHAR(50) NULL, `site` VARCHAR(100) NULL, `start_time` DATETIME NOT NULL, `stop_time` DATETIME NULL, `started_by_user_id` INT NOT NULL, `stopped_by_user_id` INT NULL, `notes` TEXT NULL, CONSTRAINT `fk_iv_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_iv_starter` FOREIGN KEY (`started_by_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE, CONSTRAINT `fk_iv_stopper` FOREIGN KEY (`stopped_by_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_intake_output_table = "CREATE TABLE IF NOT EXISTS `intake_output` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `shift_date` DATE NOT NULL, `shift_time` ENUM('Day','Evening','Night') NOT NULL, `entry_type` ENUM('Intake', 'Output') NOT NULL, `source_description` VARCHAR(100) NOT NULL, `volume_ml` INT NOT NULL, `recorded_by_user_id` INT NOT NULL, `recorded_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT `fk_io_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_io_recorder` FOREIGN KEY (`recorded_by_user_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_lab_results_table = "CREATE TABLE IF NOT EXISTS `lab_results` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL, `test_name` VARCHAR(100) NOT NULL, `result_value` VARCHAR(100) NULL, `units` VARCHAR(50) NULL, `reference_range` VARCHAR(100) NULL, `collection_datetime` DATETIME NULL, `result_datetime` DATETIME NULL, `status` ENUM('Ordered','Pending','Final','Corrected') DEFAULT 'Pending', `notes` TEXT NULL, CONSTRAINT `fk_lab_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_discharge_summaries_table = "CREATE TABLE IF NOT EXISTS `discharge_summaries` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `patient_id` INT NOT NULL UNIQUE, `discharge_date` DATETIME NOT NULL, `final_diagnosis` TEXT NULL, `condition_at_discharge` TEXT NULL, `discharge_instructions` TEXT NULL, `follow_up_details` TEXT NULL, `physician_id` INT NOT NULL, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, CONSTRAINT `fk_discharge_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE ON UPDATE CASCADE, CONSTRAINT `fk_discharge_physician` FOREIGN KEY (`physician_id`) REFERENCES `users`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
$sql_create_audit_log_table = "CREATE TABLE IF NOT EXISTS `audit_log` ( `id` INT AUTO_INCREMENT PRIMARY KEY, `user_id` INT NULL, `username` VARCHAR(50) NULL, `action_type` VARCHAR(100) NOT NULL, `target_type` VARCHAR(50) NULL, `target_id` INT NULL, `details` TEXT NULL, `ip_address` VARCHAR(45) NULL, `timestamp` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";


// --- Execute Table Creation Queries ---
if (!@$conn->query($sql_create_users_table)) { error_log("DB Setup Error (Users): " . $conn->error); }
if (!@$conn->query($sql_create_patients_table)) { error_log("DB Setup Error (Patients): " . $conn->error); }
if (!@$conn->query($sql_create_vitals_table)) { error_log("DB Setup Error (Vitals): " . $conn->error); }
if (!@$conn->query($sql_create_prescriptions_table)) { error_log("DB Setup Error (Prescriptions): " . $conn->error); }
if (!@$conn->query($sql_create_medication_logs_table)) { error_log("DB Setup Error (Med Logs): " . $conn->error); }
if (!@$conn->query($sql_create_progress_notes_table)) { error_log("DB Setup Error (Notes): " . $conn->error); }
if (!@$conn->query($sql_create_iv_infusions_table)) { error_log("DB Setup Error (IV): " . $conn->error); }
if (!@$conn->query($sql_create_intake_output_table)) { error_log("DB Setup Error (I&O): " . $conn->error); }
if (!@$conn->query($sql_create_lab_results_table)) { error_log("DB Setup Error (Labs): " . $conn->error); }
if (!@$conn->query($sql_create_discharge_summaries_table)) { error_log("DB Setup Error (Discharge): " . $conn->error); }
if (!@$conn->query($sql_create_audit_log_table)) { error_log("DB Setup Error (Audit): " . $conn->error); }

// --- Function to Check if User Exists ---
if (!function_exists('userExists')) {
    function userExists($conn_check, $username_check) {
        if (!$conn_check || $conn_check->connect_error) { return true; }
        $check_sql = "SELECT `id` FROM `users` WHERE `username` = ? LIMIT 1";
        $stmt = $conn_check->prepare($check_sql);
        if ($stmt === false) { error_log("Prepare failed (user check): " . $conn_check->error); return true; }
        $stmt->bind_param("s", $username_check);
        if (!$stmt->execute()) { error_log("Execute failed (user check): " . $stmt->error); $stmt->close(); return true; }
        $stmt->store_result();
        $exists = $stmt->num_rows > 0;
        $stmt->close();
        return $exists;
    }
}

// --- Insert Default Data (Using Hashed Passwords) ---
$default_password = 'password';
$default_password_hash = password_hash($default_password, PASSWORD_DEFAULT);
$doctor_id_for_patient = null;

if ($default_password_hash !== false) {
    // Insert default users (Admin, Nurse, Doctor)
    if (!userExists($conn, 'admin1')) {
        $sql = "INSERT INTO `users` (`username`, `password`, `role`, `first_name`, `last_name`, `employee_id`, `department`, `contact_number`, `email`, `is_active`) VALUES (?, ?, 'admin', 'System', 'Admin', 'ADM001', 'IT', '111-1111', 'admin@hospital.local', 1)";
        $stmt = $conn->prepare($sql); if ($stmt) { $stmt->bind_param("ss", $un, $pw); $un='admin1'; $pw=$default_password_hash; if(!$stmt->execute()){ error_log("Insert admin failed: ".$stmt->error); } $stmt->close(); } else { error_log("Prepare admin failed: ".$conn->error); }
    }
    if (!userExists($conn, 'nurse1')) {
        $sql = "INSERT INTO `users` (`username`, `password`, `role`, `first_name`, `last_name`, `employee_id`, `department`, `contact_number`, `email`, `license_number`, `is_active`) VALUES (?, ?, 'nurse', 'Nancy', 'Nurse', 'NRS001', 'General Ward', '222-2222', 'nurse1@hospital.local', 'RN12345', 1)";
        $stmt = $conn->prepare($sql); if ($stmt) { $stmt->bind_param("ss", $un, $pw); $un='nurse1'; $pw=$default_password_hash; if(!$stmt->execute()){ error_log("Insert nurse failed: ".$stmt->error); } $stmt->close(); } else { error_log("Prepare nurse failed: ".$conn->error); }
    }
    if (!userExists($conn, 'doctor1')) {
        $sql = "INSERT INTO `users` (`username`, `password`, `role`, `first_name`, `last_name`, `employee_id`, `department`, `contact_number`, `email`, `license_number`, `specialty`, `is_active`) VALUES (?, ?, 'doctor', 'David', 'Doctor', 'DOC001', 'Internal Medicine', '333-3333', 'doctor1@hospital.local', 'MD67890', 'Cardiology', 1)";
        $stmt = $conn->prepare($sql); if ($stmt) { $stmt->bind_param("ss", $un, $pw); $un='doctor1'; $pw=$default_password_hash; if($stmt->execute()){ $doctor_id_for_patient = $conn->insert_id; } else { error_log("Insert doctor failed: ".$stmt->error); } $stmt->close(); } else { error_log("Prepare doctor failed: ".$conn->error); }
    } else {
        $find_sql = "SELECT id FROM users WHERE username = 'doctor1'"; $result = $conn->query($find_sql);
        if ($result && $result->num_rows > 0) { $row = $result->fetch_assoc(); $doctor_id_for_patient = $row['id']; }
    }

    // Insert default patient (with default NFC UID)
    if ($doctor_id_for_patient !== null) {
        $p_check = "SELECT id FROM patients WHERE first_name = 'Jane' AND last_name = 'Smith'"; $p_res = $conn->query($p_check);
        if ($p_res && $p_res->num_rows == 0) {
            $sql_patient = "INSERT INTO patients (nfc_uid, first_name, last_name, date_of_birth, gender, address, phone_number, emergency_contact_name, emergency_contact_phone, date_admitted, admitting_diagnosis, assigned_doctor_id, allergies, medical_history) VALUES (?, 'Jane', 'Smith', '1990-01-20', 'Female', '123 Health St, Wellness City', '555-1234', 'John Smith', '555-5678', NOW(), 'Community Acquired Pneumonia', ?, 'Penicillin (rash)', 'Previous appendectomy (2010), Mild Asthma')";
            $stmt_patient = $conn->prepare($sql_patient);
            if ($stmt_patient) {
                // This is the default NFC tag ID you will write to your NTAG 215 tag
                $nfc_default = 'PATIENT_JSMITH_001';
                $stmt_patient->bind_param("si", $nfc_default, $doctor_id_for_patient);
                if(!$stmt_patient->execute()){ error_log("Insert patient failed: ".$stmt_patient->error); }
                $stmt_patient->close();
            } else { error_log("Prepare patient failed: ".$conn->error); }
        }
    } else { error_log("Cannot insert default patient - Doctor ID not found."); }
} else { error_log("Security Error: password_hash failed. Cannot insert default users."); }

// --- Function to safely close connection ---
if (!function_exists('closeDbConnection')) {
    function closeDbConnection($connection) {
        if ($connection && $connection instanceof mysqli && $connection->thread_id) {
            $connection->close();
        }
    }
}
?>

