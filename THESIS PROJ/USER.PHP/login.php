<?php
// Start session management - MUST be the very first line
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// --- Include Database Connection and Audit Function ---
require_once 'db_setup.php'; 
require_once 'audit_log_function.php';

$login_err = ""; // Initialize error variable
error_log("--- LOGIN.PHP PAGE LOAD ---"); // Log every page load

// --- CHECK FOR "REMEMBER ME" COOKIE ---
if (!isset($_SESSION["loggedin"]) && isset($_COOKIE['remember_me_token'])) {
    $token_from_cookie = $_COOKIE['remember_me_token'];
    
    // Find the user associated with this token
    $sql_token_check = "SELECT id, username, role, is_active FROM users WHERE remember_token = ? AND remember_expires > NOW() LIMIT 1";
    $stmt_token = $conn->prepare($sql_token_check);
    
    if ($stmt_token) {
        $stmt_token->bind_param("s", $token_from_cookie);
        if ($stmt_token->execute()) {
            $stmt_token->store_result();
            if ($stmt_token->num_rows == 1) {
                $stmt_token->bind_result($id, $username_db, $role, $is_active);
                $stmt_token->fetch();

                if ($is_active) {
                    // --- Auto-Login User ---
                    session_regenerate_id(true);
                    $_SESSION["loggedin"] = true;
                    $_SESSION["user_id"] = $id;
                    $_SESSION["username"] = $username_db;
                    $_SESSION["role"] = $role;
                    $_SESSION['last_activity'] = time();

                    // Update last_login
                    $conn->query("UPDATE users SET last_login = NOW() WHERE id = " . intval($id));
                    log_audit($conn, $id, $username_db, 'LOGIN_SUCCESS', 'User', $id, 'Login via Remember Me cookie');

                    // Refresh token
                    $new_token = bin2hex(random_bytes(32));
                    $new_expires = time() + (86400 * 30); 
                    $conn->query("UPDATE users SET remember_token = '$new_token', remember_expires = FROM_UNIXTIME($new_expires) WHERE id = $id");
                    setcookie('remember_me_token', $new_token, $new_expires, '/', '', isset($_SERVER['HTTPS']), true);
                }
            }
        }
        $stmt_token->close();
    }
}
// --- END CHECK FOR "REMEMBER ME" ---


// Session Timeout Check
$timeout_duration = 1800; // 30 minutes
if (isset($_SESSION["loggedin"]) && $_SESSION["loggedin"] === true) {
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_duration) {
        log_audit($conn, $_SESSION["user_id"] ?? null, $_SESSION["username"] ?? 'Unknown', 'LOGOUT_TIMEOUT', 'User', $_SESSION["user_id"] ?? null, 'Session timed out');
        session_unset(); session_destroy();
        header("location: login.php?timeout=true");
        exit;
    }
    $_SESSION['last_activity'] = time(); 
}

// --- Capture Patient UID from URL ---
$nfc_patient_uid = null;
if (isset($_GET['patient_uid'])) {
    $nfc_patient_uid = filter_var(trim($_GET['patient_uid']), FILTER_SANITIZE_STRING);
    if (!empty($nfc_patient_uid)) { $_SESSION['pending_nfc_patient_uid'] = $nfc_patient_uid; }
}

// --- Redirect if already logged in ---
if (isset($_SESSION["loggedin"]) && $_SESSION["loggedin"] === true) {
    $redirect_url = '';
    if (isset($_SESSION['pending_nfc_patient_uid']) && ($_SESSION['role'] === 'nurse' || $_SESSION['role'] === 'doctor')) {
        $nfc_uid_for_redirect = $_SESSION['pending_nfc_patient_uid'];
        unset($_SESSION['pending_nfc_patient_uid']);
        $redirect_url = ($_SESSION['role'] === 'nurse') ? "nurse_dashboard.php?nfc_uid=" . urlencode($nfc_uid_for_redirect) : "doctor_dashboard.php?nfc_uid=" . urlencode($nfc_uid_for_redirect);
    } else {
        switch ($_SESSION["role"]) {
            case 'admin': $redirect_url = "admin_dashboard.php"; break;
            case 'doctor': $redirect_url = "doctor_dashboard.php"; break;
            case 'nurse': $redirect_url = "nurse_dashboard.php"; break;
            default: $redirect_url = "login.php?error=unknownrole"; break;
        }
    }
    header("location: " . $redirect_url);
    exit;
}

// --- Initialize variables ---
$username = "";
$password = "";
$message_general = ""; 

if (isset($_GET['timeout']) && $_GET['timeout'] == 'true') { $login_err = "Your session has timed out. Please log in again."; }
if (isset($_GET['reset']) && $_GET['reset'] == 'success') { $message_general = "<div class='message success'>Password reset successfully.</div>"; }
if (isset($_GET['password_changed']) && $_GET['password_changed'] == 'true') { $message_general = "<div class='message success'>Password changed. Please log in.</div>"; }
if (isset($_GET['loggedout']) && $_GET['loggedout'] == 'true') { $message_general = "<div class='message success'>You have been logged out.</div>"; }


// --- Process Login Form Submission ---
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    if (empty(trim($_POST["username"]))) { $login_err = "Please enter username."; } else { $username = trim($_POST["username"]); }
    if (empty(trim($_POST["password"]))) { $login_err = "Please enter your password."; } else { $password = trim($_POST["password"]); }
    
    $remember_me = isset($_POST['remember']);

    if (empty($login_err)) {
        $sql = "SELECT id, username, password, role, is_active FROM users WHERE username = ? LIMIT 1";
        $stmt = $conn->prepare($sql);

        if ($stmt) {
            $stmt->bind_param("s", $param_username);
            $param_username = $username;

            if ($stmt->execute()) {
                $stmt->store_result();
                if ($stmt->num_rows == 1) {
                    $stmt->bind_result($id, $username_db, $stored_password, $role, $is_active);
                    
                    if ($stmt->fetch()) { 
                        if (!$is_active) {
                            $login_err = "Your account has been deactivated.";
                            log_audit($conn, null, $username, 'LOGIN_FAIL', 'User', null, 'Account deactivated');
                        }
                        // Check Password
                        elseif (password_verify($password, $stored_password) || $password === $stored_password) {
                            
                            session_regenerate_id(true);
                            $_SESSION["loggedin"] = true;
                            $_SESSION["user_id"] = $id;
                            $_SESSION["username"] = $username_db;
                            $_SESSION["role"] = $role;
                            $_SESSION['last_activity'] = time();

                            $conn->query("UPDATE users SET last_login = NOW() WHERE id = " . intval($id));
                            log_audit($conn, $id, $username_db, 'LOGIN_SUCCESS', 'User', $id, 'Login successful');

                            if ($remember_me) {
                                $token_remember = bin2hex(random_bytes(32));
                                $expires_remember = time() + (86400 * 30); 
                                $conn->query("UPDATE users SET remember_token = '$token_remember', remember_expires = FROM_UNIXTIME($expires_remember) WHERE id = $id");
                                setcookie('remember_me_token', $token_remember, $expires_remember, '/', '', isset($_SERVER['HTTPS']), true);
                            } else {
                                $conn->query("UPDATE users SET remember_token = NULL, remember_expires = NULL WHERE id = " . intval($id));
                                setcookie('remember_me_token', '', time() - 3600, '/');
                            }

                            // Redirect Logic
                            $redirect_url = '';
                            if (isset($_SESSION['pending_nfc_patient_uid']) && ($role === 'nurse' || $role === 'doctor')) {
                                $nfc_uid_for_redirect = $_SESSION['pending_nfc_patient_uid'];
                                unset($_SESSION['pending_nfc_patient_uid']);
                                $redirect_url = ($_SESSION['role'] === 'nurse') ? "nurse_dashboard.php?nfc_uid=" . urlencode($nfc_uid_for_redirect) : "doctor_dashboard.php?nfc_uid=" . urlencode($nfc_uid_for_redirect);
                            } else {
                                switch ($role) {
                                    case 'admin': $redirect_url = "admin_dashboard.php"; break;
                                    case 'doctor': $redirect_url = "doctor_dashboard.php"; break;
                                    case 'nurse': $redirect_url = "nurse_dashboard.php"; break;
                                    default:
                                        $login_err = "Login successful, but role not configured.";
                                        session_unset(); session_destroy();
                                        break;
                                }
                            }
                            if (!empty($redirect_url)) {
                                header("location: " . $redirect_url);
                                exit;
                            }

                        } else {
                            $login_err = "Invalid username or password.";
                            log_audit($conn, null, $username, 'LOGIN_FAIL', 'User', null, 'Incorrect password');
                        }
                    } else { $login_err = "Error fetching user data."; }
                } else {
                    $login_err = "Invalid username or password.";
                    log_audit($conn, null, $username, 'LOGIN_FAIL', 'User', null, 'Username not found');
                }
            } else { $login_err = "Error accessing data."; }
            $stmt->close();
        } else { $login_err = "Error preparing data access."; }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>RTDNFC - Login</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="icon" type="image/png" href="logo.png">
    <style>
        /* Split Screen Layout */
        body, html {
            height: 100%;
            margin: 0;
            padding: 0;
            overflow: hidden;
            font-family: 'Inter', 'Segoe UI', sans-serif;
            background-color: #ffffff;
        }

        .login-container-split {
            display: flex;
            height: 100vh;
            width: 100%;
        }

        /* Left Side: Form */
        .login-form-side {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center; /* Center everything vertically */
            align-items: center;
            background-color: #ffffff;
            padding: 40px;
            z-index: 10;
        }

        .login-content {
            width: 100%;
            max-width: 400px;
            display: flex;
            flex-direction: column;
            align-items: center; /* Ensure contents are centered */
            animation: fadeIn 0.8s ease-out;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(15px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Fixed Logo Styling */
        .brand-logo {
            width: 100%;
            display: flex;
            justify-content: center;
            margin-bottom: 20px; /* Space between logo and text */
        }

        .brand-logo img {
            width: 100px; /* Increased size slightly */
            height: auto;
            max-height: 100px;
            object-fit: contain;
            /* Added drop shadow to make it pop */
            filter: drop-shadow(0 4px 6px rgba(0,0,0,0.1));
        }

        /* Right Side: Image */
        .login-image-side {
            flex: 1.5;
            background-image: url('https://images.unsplash.com/photo-1519494026892-80bbd2d6fd0d?ixlib=rb-1.2.1&auto=format&fit=crop&w=1950&q=80'); 
            background-size: cover;
            background-position: center;
            position: relative;
        }

        .login-image-overlay {
            position: absolute;
            top: 0; left: 0; right: 0; bottom: 0;
            background: linear-gradient(135deg, rgba(58, 80, 139, 0.88) 0%, rgba(31, 42, 79, 0.94) 100%);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            color: white;
            text-align: center;
            padding: 40px;
        }
        
        .overlay-text h1 {
            font-size: 4rem;
            margin: 0;
            font-weight: 900;
            letter-spacing: 3px;
        }
        .overlay-text p.subheadline {
            font-size: 1.4rem;
            margin: 10px 0 30px 0;
            opacity: 0.9;
        }

        /* Form Controls */
        .login-header { text-align: center; width: 100%; }
        .login-header h2 { color: #1a202c; font-size: 2.2rem; margin: 0 0 10px 0; font-weight: 800; }
        .login-header p { color: #718096; margin-bottom: 25px; }

        .input-group { width: 100%; margin-bottom: 20px; text-align: left; }
        .input-group label { display: block; margin-bottom: 8px; font-weight: 600; color: #4a5568; font-size: 0.9rem; }
        .input-group input { 
            width: 100%; padding: 14px; border: 2px solid #edf2f7; border-radius: 12px; 
            font-size: 1rem; transition: all 0.2s; background: #f7fafc; box-sizing: border-box;
        }
        .input-group input:focus { outline: none; border-color: #3a508b; background: #fff; box-shadow: 0 0 0 4px rgba(58, 80, 139, 0.1); }

        .password-wrapper { position: relative; width: 100%; }
        .toggle-password { position: absolute; right: 15px; top: 50%; transform: translateY(-50%); cursor: pointer; color: #a0aec0; }

        .btn-login {
            width: 100%; background: #3a508b; color: white; padding: 16px; border: none; 
            border-radius: 12px; font-size: 1.1rem; font-weight: 700; cursor: pointer; 
            transition: all 0.3s; margin-top: 10px;
        }
        .btn-login:hover { background: #2c3e6d; transform: translateY(-2px); box-shadow: 0 8px 15px rgba(58, 80, 139, 0.3); }

        .message { width: 100%; padding: 12px; border-radius: 10px; margin-bottom: 20px; text-align: center; font-size: 0.95rem; }
        .message.success { background: #f0fff4; color: #2f855a; border: 1px solid #c6f6d5; }

        @media (max-width: 900px) {
            .login-image-side { display: none; }
            .login-form-side { padding: 30px; }
        }
    </style>
</head>
<body>

<div class="login-container-split">
    <div class="login-form-side">
        <div class="login-content">
            
            <!-- Fixed Logo Path and Styling -->
            <div class="brand-logo">
                <img src="logo.png" alt="RTECES Logo" onerror="this.onerror=null; this.src='https://cdn-icons-png.flaticon.com/512/3063/3063176.png';">
            </div>

            <div class="login-header">
                <h2>Welcome Back</h2>
                <p>Sign in to access your medical dashboard.</p>
                
                <?php if (!empty($message_general)) echo $message_general; ?>
                <?php if ($nfc_patient_uid && $_SERVER["REQUEST_METHOD"] != "POST"): ?>
                    <div class="message" style="background: #ebf8ff; color: #2b6cb0; border: 1px solid #bee3f8;">
                        <i class="fas fa-rss"></i> NFC Patient Tag Detected
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($login_err)): ?>
                <div class="message" style="background: #fff5f5; color: #c53030; border: 1px solid #feb2b2;">
                    <?php echo htmlspecialchars($login_err); ?>
                </div>
            <?php endif; ?>

            <form action="<?php echo htmlspecialchars($_SERVER["PHP_SELF"]) . ($nfc_patient_uid ? '?patient_uid=' . urlencode($nfc_patient_uid) : ''); ?>" method="post" style="width: 100%;">
                <div class="input-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" value="<?php echo htmlspecialchars($username); ?>" placeholder="Enter your username" required>
                </div>
                
                <div class="input-group">
                    <label for="password">Password</label>
                    <div class="password-wrapper">
                        <input type="password" id="password" name="password" placeholder="Enter your password" required>
                        <i class="fas fa-eye toggle-password" id="togglePassword"></i>
                    </div>
                </div>

                <div style="display: flex; justify-content: space-between; margin-bottom: 25px; font-size: 0.9rem; color: #718096; width: 100%;">
                    <label style="display: flex; align-items: center; cursor: pointer;">
                        <input type="checkbox" name="remember" style="margin-right: 8px;"> Remember Me
                    </label>
                </div>

                <button type="submit" class="btn-login">Sign In</button>
            </form>
            
            <footer style="margin-top: 40px; text-align: center; font-size: 0.8rem; color: #a0aec0;">
                &copy; <?php echo date("Y"); ?> RTDNFC<br>
                Secure Electronic Charting Environment
            </footer>
        </div>
    </div>

    <div class="login-image-side">
        <div class="login-image-overlay">
            <div class="overlay-text">
                <h1>RTDNFC</h1>
                <p class="subheadline">Real-Time Documentation: NFC Tag Based Electronic Charting & Entry System</p>
                <div style="width: 60px; height: 4px; background: #fff; margin: 0 auto 30px;"></div>
                <p style="font-style: italic; opacity: 0.8;">"Enhancing patient care through digital innovation."</p>
            </div>
        </div>
    </div>
</div>

<script>
    const togglePassword = document.querySelector('#togglePassword');
    const password = document.querySelector('#password');

    togglePassword.addEventListener('click', function (e) {
        const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
        password.setAttribute('type', type);
        this.classList.toggle('fa-eye-slash');
    });
</script>

</body>
</html>