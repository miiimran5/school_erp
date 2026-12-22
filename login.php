<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'config/database.php';
require_once 'config/config.php';
require_once 'includes/school.php';

$message = "";
$school_options = array();
$school_registry_available = false;
$school_lookup = $master_conn->query("SHOW TABLES LIKE 'school_portal_schools'");
if ($school_lookup && $school_lookup->num_rows > 0) {
    $school_registry_available = true;
    $school_result = $master_conn->query("SELECT school_code, school_name FROM school_portal_schools WHERE status='Active' ORDER BY is_primary DESC, school_name");
    if ($school_result) {
        while ($school_row = $school_result->fetch_assoc()) {
            $school_options[] = $school_row;
        }
    }
}

if (isset($_POST['login'])) {
    $username = trim((string)($_POST['username'] ?? ''));
    $password_input = (string)($_POST['password'] ?? '');
    $school_code = strtoupper(trim((string)($_POST['school_code'] ?? '')));
    $selected_portal = (string)($_POST['portal_type'] ?? 'school');
    if (!in_array($selected_portal, array('admin', 'student', 'teacher', 'school'), true)) {
        $selected_portal = 'school';
    }
    $login_conn = $master_conn;
    $school_valid = true;
    $user = null;
    $is_super_admin = $school_registry_available && $school_code === ERP_SUPER_ADMIN_CODE;

    if ($is_super_admin) {
        $stmt = $master_conn->prepare('SELECT id,full_name,username,password_hash,status FROM super_admin_accounts WHERE username=? AND status=1 LIMIT 1');
        if (!$stmt) {
            $school_valid = false;
            $message = 'Super Admin login is unavailable. Check the control database setup.';
        } else {
            $stmt->bind_param('s', $username);
            if ($stmt->execute()) {
                $candidate = $stmt->get_result()->fetch_assoc();
                if ($candidate) {
                    $password_info = password_get_info($candidate['password_hash']);
                    $valid_password = $password_info['algo'] !== null
                        ? password_verify($password_input, $candidate['password_hash'])
                        : hash_equals((string)$candidate['password_hash'], md5($password_input));
                    if ($valid_password) {
                        $user = array(
                            'id' => $candidate['id'],
                            'role_id' => 1,
                            'full_name' => $candidate['full_name'],
                            'username' => $candidate['username'],
                            'account_type' => 'Super Admin',
                            'linked_id' => null
                        );
                        if ($password_info['algo'] === null) {
                            $upgraded_password = password_hash($password_input, PASSWORD_DEFAULT);
                            $upgrade = $master_conn->prepare('UPDATE super_admin_accounts SET password_hash=? WHERE id=?');
                            if ($upgrade) {
                                $upgrade->bind_param('si', $upgraded_password, $candidate['id']);
                                $upgrade->execute();
                                $upgrade->close();
                            }
                        }
                    }
                }
            }
            $stmt->close();
        }
    } elseif ($school_registry_available) {
        $school_stmt = $master_conn->prepare("SELECT database_name FROM school_portal_schools WHERE school_code=? AND status='Active' LIMIT 1");
        if (!$school_stmt) {
            $school_valid = false;
            $message = 'School login is unavailable. Ask the Super Admin to check the database setup.';
        } else {
            $school_stmt->bind_param('s', $school_code);
            $school_stmt->execute();
            $school_record = $school_stmt->get_result()->fetch_assoc();
            $school_stmt->close();
            if (!$school_record || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $school_record['database_name']) || $school_record['database_name'] === DB_CONTROL_NAME) {
                $school_valid = false;
                $message = 'Select an active school.';
            } else {
                try {
                    $login_conn = erp_open_database($school_record['database_name']);
                } catch (Throwable $exception) {
                    error_log('School login database connection failed: ' . $exception->getMessage());
                    $school_valid = false;
                    $message = 'This school database is unavailable. Contact the Super Admin.';
                }
            }
        }
    }

    if ($school_valid && !$user && !$is_super_admin) {
        $conn = $login_conn;
        $stmt = $conn->prepare('SELECT id, role_id, full_name, username, password, account_type, linked_id FROM users WHERE username=? AND status=1 AND role_id<>1 LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('s', $username);
            if ($stmt->execute()) {
                $candidate = $stmt->get_result()->fetch_assoc();
                if ($candidate && (int)$candidate['role_id'] !== 1) {
                    $password_info = password_get_info($candidate['password']);
                    if ($password_info['algo'] !== null) {
                        if (password_verify($password_input, $candidate['password'])) {
                            $user = $candidate;
                        }
                    } elseif (hash_equals((string)$candidate['password'], md5($password_input))) {
                        $user = $candidate;
                        $upgraded_password = password_hash($password_input, PASSWORD_DEFAULT);
                        $upgrade = $conn->prepare('UPDATE users SET password=? WHERE id=?');
                        if ($upgrade) {
                            $upgrade->bind_param('si', $upgraded_password, $candidate['id']);
                            $upgrade->execute();
                            $upgrade->close();
                        }
                    }
                }
            }
            $stmt->close();
        }
        if (!$user) {
            $stmt = $conn->prepare("SELECT s.id, s.admission_no AS username, s.student_name AS full_name, s.dob FROM students s LEFT JOIN users u ON u.account_type='Student' AND u.linked_id=s.id WHERE s.admission_no=? AND s.status=1 AND u.id IS NULL LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $username);
                $stmt->execute();
                $student = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($student && hash_equals(md5(date('dmY', strtotime($student['dob']))), md5($password_input))) {
                    $user = array('id' => 0, 'role_id' => 7, 'full_name' => $student['full_name'], 'username' => $student['username'], 'account_type' => 'Student', 'linked_id' => $student['id']);
                }
            }
        }
        if (!$user) {
            $stmt = $conn->prepare("SELECT t.id, t.mobile AS username, t.full_name, t.date_of_birth FROM teachers t LEFT JOIN users u ON u.account_type='Teacher' AND u.linked_id=t.id WHERE t.mobile=? AND t.status=1 AND t.mobile IS NOT NULL AND t.mobile <> '' AND u.id IS NULL LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $username);
                $stmt->execute();
                $teacher = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($teacher && $teacher['date_of_birth'] && hash_equals(md5(date('dmY', strtotime($teacher['date_of_birth']))), md5($password_input))) {
                    $user = array('id' => 0, 'role_id' => 5, 'full_name' => $teacher['full_name'], 'username' => $teacher['username'], 'account_type' => 'Teacher', 'linked_id' => $teacher['id']);
                }
            }
        }
    }

    if ($user) {

        $account_type = (string)($user['account_type'] ?? '');
        if ((int)$user['role_id'] === 7) {
            $account_type = 'Student';
        } elseif ((int)$user['role_id'] === 5) {
            $account_type = 'Teacher';
        } elseif ((int)$user['role_id'] === 1) {
            $account_type = 'Super Admin';
        } elseif ($account_type === '') {
            $account_type = 'Admin';
        }
        $expected_portal_role = array('admin' => 'Admin', 'student' => 'Student', 'teacher' => 'Teacher');
        if (isset($expected_portal_role[$selected_portal])
            && $account_type !== $expected_portal_role[$selected_portal]
            && !($selected_portal === 'admin' && $account_type === 'Super Admin')) {
            $user = null;
            $message = 'These login details do not belong to the selected portal. Choose the correct login type and try again.';
        }
    }

    if ($user) {
        session_regenerate_id(true);
        $_SESSION['user_id']   = $user['id'];
        $_SESSION['username']  = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role_id']   = $user['role_id'];
        $_SESSION['account_type'] = $account_type;
        $_SESSION['linked_id'] = $user['linked_id'] ?? null;
        $_SESSION['erp_school_code'] = $is_super_admin
            ? ERP_SUPER_ADMIN_CODE
            : ($school_registry_available ? $school_code : '');

        header("Location: " . ($account_type === 'Super Admin' ? 'modules/settings/index.php' : ($account_type === 'Student' ? 'modules/portal/student.php' : ($account_type === 'Parent' ? 'modules/portal/parent.php' : ($account_type === 'Teacher' ? 'modules/portal/teacher.php' : 'modules/dashboard/index.php')))));
        exit;

    } elseif ($message === '') {

        $message = "Invalid Username or Password.";

    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title><?= school_e(school_setting('app_name', APP_NAME)); ?> - Login</title>

<link rel="stylesheet" href="assets/css/app.css">

<style>
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;min-height:100vh;color:#18243b;font-family:Inter,"Segoe UI",Arial,sans-serif;background:linear-gradient(rgba(238,243,251,.34),rgba(238,243,251,.34)),url("<?= school_e(BASE_URL . '/uploads/branding/' . rawurlencode(basename(school_setting('login_background', 'educare-erp-login-background.png')))); ?>") center / cover fixed,#eef3fb}
.site-nav{height:78px;padding:0 max(5vw,24px);display:flex;align-items:center;justify-content:space-between;background:rgba(255,255,255,.96);border-bottom:1px solid #edf0f7}
.brand{display:flex;align-items:center;gap:12px;color:#172033;text-decoration:none;font-size:20px;font-weight:800}
.brand img{width:46px;height:46px;object-fit:contain}
.nav-links{display:flex;align-items:center;gap:30px}
.nav-links a{color:#475569;text-decoration:none;font-size:14px;font-weight:600}
.nav-links a:hover{color:#4f46e5}
.nav-links .get-started{padding:12px 19px;border:0;border-radius:10px;background:#5b4be8;color:#fff;font:inherit;font-size:14px;font-weight:700;cursor:pointer}
.home-screen{min-height:calc(100vh - 78px)}
.page{display:none;max-width:1200px;margin:0 auto;padding:62px 24px 72px}
.page.is-active{display:block}
.intro{text-align:center;margin:0 auto 38px}
.eyebrow{display:inline-flex;padding:8px 14px;border-radius:99px;background:#eeecff;color:#5344d7;font-size:12px;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.intro h1{margin:17px 0 10px;font-size:clamp(30px,4vw,46px);letter-spacing:-.04em}
.intro p{margin:0;color:#65728b;font-size:16px}
.portal-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:20px}
.portal-card{--accent:#5145cd;--soft:#efedff;position:relative;width:100%;min-height:312px;padding:23px 18px 21px;border:1px solid #e5e9f3;border-radius:20px;background:#fff;color:inherit;text-align:center;cursor:pointer;box-shadow:0 9px 26px rgba(34,48,82,.055);transition:transform .18s,border-color .18s,box-shadow .18s}
.portal-card:hover{transform:translateY(-4px);box-shadow:0 17px 34px rgba(34,48,82,.11)}
.portal-card[aria-pressed="true"]{border:2px solid var(--accent);padding:22px 17px 20px;box-shadow:0 12px 30px color-mix(in srgb,var(--accent) 17%,transparent)}
.portal-card[data-portal="student"]{--accent:#e9a524;--soft:#fff5dc}
.portal-card[data-portal="teacher"]{--accent:#17a578;--soft:#e2f8ef}
.portal-card[data-portal="school"]{--accent:#2582d9;--soft:#e7f3ff}
.portal-art{width:104px;height:104px;margin:12px auto 19px;display:grid;place-items:center;border-radius:24px;background:var(--soft)}
.portal-art img{display:block;width:92px;height:92px;object-fit:contain}
.portal-label{display:inline-block;padding:7px 12px;border-radius:99px;background:var(--soft);color:var(--accent);font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase}
.portal-card h2{margin:13px 0 7px;font-size:20px}
.portal-card p{min-height:36px;margin:0;color:#758198;font-size:13px;line-height:1.45}
.card-action{display:inline-block;margin-top:15px;padding:10px 17px;border-radius:10px;background:var(--accent);color:#fff;font-size:12px;font-weight:800;letter-spacing:.03em}
.login-panel{display:none;max-width:570px;margin:30px auto 0;padding:28px 32px;border:1px solid #e8ebf4;border-radius:18px;background:#fff;box-shadow:0 15px 40px rgba(34,48,82,.08)}
.login-panel.is-active{display:block}
.portal-grid.is-hidden,.intro.is-hidden{display:none}
.login-panel h2{margin:0 0 6px;font-size:23px;text-align:center}
.panel-hint{margin:0 0 19px;color:#758198;text-align:center;font-size:14px}
.field-label{display:block;margin:14px 0 7px;color:#344158;font-size:13px;font-weight:700}
.login-panel input,.login-panel select{width:100%;min-height:46px;padding:11px 13px;border:1px solid #dce2ed;border-radius:10px;background:#fff;color:#1f2937;font-size:15px}
.login-submit{width:100%;margin-top:19px;padding:14px;border:0;border-radius:10px;background:#5145cd;color:#fff;font-size:15px;font-weight:800;cursor:pointer}
.login-submit:hover{background:#4035b4}
.help-text{margin:16px 0 0;color:#68758b;font-size:12px;line-height:1.6}
.error{margin:0 0 15px;padding:11px 13px;border-radius:9px;background:#fff0f0;color:#b42318;text-align:center;font-size:14px}
.setup-message{margin:0 0 15px;padding:11px;border-radius:9px;background:#fff8e6;color:#8a5b00;font-size:13px;line-height:1.5}
.site-footer{display:none;padding:22px;text-align:center;color:#68758b;font-size:12px}
.site-footer.is-active{display:block}
.site-footer p{margin:0 0 8px}
.back-to-portals{display:block;margin:16px auto 0;padding:8px 12px;border:0;background:transparent;color:#5145cd;font-weight:700;cursor:pointer}
.mobile-login-link{display:none}
@media(max-width:900px){.portal-grid{grid-template-columns:repeat(2,minmax(0,1fr));max-width:700px;margin:0 auto}.page{padding-top:44px}}
@media(max-width:600px){.site-nav{height:auto;min-height:70px;padding:10px 16px;flex-wrap:wrap}.nav-links{width:100%;gap:20px;overflow-x:auto;padding:9px 0 3px;justify-content:flex-start}.nav-links a:not(.get-started){display:block;white-space:nowrap}.nav-links .get-started{order:-1;padding:9px 12px;white-space:nowrap}.brand{font-size:16px}.brand img{width:36px;height:36px}.page{padding:36px 16px 48px}.portal-grid{gap:12px}.portal-card{min-height:266px;padding:16px 11px}.portal-card[aria-pressed="true"]{padding:15px 10px}.portal-art{width:88px;height:88px;margin:10px auto 13px;border-radius:20px}.portal-art img{width:78px;height:78px}.portal-card h2{font-size:17px}.portal-card p{font-size:12px}.card-action{padding:9px 12px;font-size:11px}.login-panel{padding:23px 19px}}
@media(max-width:380px){.portal-grid{grid-template-columns:1fr;max-width:360px}.portal-card{min-height:0}.portal-card p{min-height:0}.site-nav{padding-right:12px;padding-left:12px}.brand{gap:7px;font-size:14px}.brand img{width:32px;height:32px}.nav-links{gap:16px}.nav-links .get-started{padding:8px 10px;font-size:12px}}
</style>

</head>

<body>
<header class="site-nav">
    <a class="brand" href="<?= school_e(BASE_URL); ?>/index.php">
        <img src="<?= school_e(BASE_URL . '/uploads/branding/' . rawurlencode(basename(school_setting('app_logo', 'educare-erp-logo.png')))); ?>" alt="">
        <span><?= school_e(school_setting('app_name', APP_NAME)); ?></span>
    </a>
    <nav class="nav-links" aria-label="Main navigation">
        <a href="<?= school_e(BASE_URL); ?>/login.php#home" id="home-link">Home</a>
        <a href="<?= school_e(BASE_URL); ?>/login.php#about">About</a>
        <a href="<?= school_e(BASE_URL); ?>/login.php#features">Features</a>
        <a href="<?= school_e(BASE_URL); ?>/login.php#contact">Contact</a>
        <button class="get-started" id="show-logins" type="button">Get Started</button>
    </nav>
</header>
<main class="home-screen" id="home-screen" aria-label="Home"></main>
<main class="page" id="portal-screen">
    <section class="intro" id="about">
        <h1>Welcome to your school portal</h1>
        <p>Select how you want to sign in, then enter the login details provided by your school.</p>
    </section>
    <section class="portal-grid" id="features" aria-label="Choose a login portal">
        <button class="portal-card" type="button" data-portal="admin" aria-pressed="false">
            <span class="portal-art"><img src="<?= school_e(BASE_URL); ?>/assets/images/portal-admin.svg" alt=""></span>
            <span class="portal-label">For administrators</span>
            <h2>Admin Login</h2>
            <p>Manage your school's ERP and settings.</p>
            <span class="card-action">ADMIN LOGIN</span>
        </button>
        <button class="portal-card" type="button" data-portal="student" aria-pressed="false">
            <span class="portal-art"><img src="<?= school_e(BASE_URL); ?>/assets/images/portal-student.svg" alt=""></span>
            <span class="portal-label">For learners</span>
            <h2>Student Login</h2>
            <p>View attendance, lessons, results and updates.</p>
            <span class="card-action">STUDENT LOGIN</span>
        </button>
        <button class="portal-card" type="button" data-portal="teacher" aria-pressed="false">
            <span class="portal-art"><img src="<?= school_e(BASE_URL); ?>/assets/images/portal-teacher.svg" alt=""></span>
            <span class="portal-label">For educators</span>
            <h2>Teacher Login</h2>
            <p>Manage classes, attendance and student learning.</p>
            <span class="card-action">TEACHER LOGIN</span>
        </button>
        <button class="portal-card" type="button" data-portal="school" aria-pressed="false">
            <span class="portal-art"><img src="<?= school_e(BASE_URL); ?>/assets/images/portal-school.svg" alt=""></span>
            <span class="portal-label">Choose your school</span>
            <h2>School Login</h2>
            <p>Open your school's sign-in portal.</p>
            <span class="card-action">SCHOOL LOGIN</span>
        </button>
    </section>
    <button class="back-to-portals" id="back-to-home" type="button">Back to Home</button>
    <section id="login" class="login-panel<?= isset($_POST['login']) ? ' is-active' : ''; ?>" aria-live="polite">
        <h2 id="login-title">Sign in to your school</h2>
        <p class="panel-hint" id="login-hint">Choose a login type above to get started.</p>
        <?php if (!$school_registry_available && isset($_POST['login'])): ?>
            <div class="setup-message">Super Admin login is not initialized. Import database/migrations/023_super_admin_control_plane.sql and configure the control database.</div>
        <?php endif; ?>
        <?php if ($message !== ''): ?><div class="error"><?= school_e($message); ?></div><?php endif; ?>
        <form method="post" autocomplete="on">
            <input type="hidden" name="portal_type" id="portal-type" value="<?= school_e((string)($_POST['portal_type'] ?? '')); ?>">
            <?php if ($school_registry_available): ?>
                <label class="field-label" for="school_code">School or portal</label>
                <select name="school_code" id="school_code" required>
                    <option value="">Select your school</option>
                    <option value="<?= school_e(ERP_SUPER_ADMIN_CODE); ?>" data-superadmin-option="1" <?= strtoupper((string)($_POST['school_code'] ?? '')) === ERP_SUPER_ADMIN_CODE ? 'selected' : ''; ?>>Super Admin Portal</option>
                    <?php foreach ($school_options as $school_option): ?>
                        <option value="<?= school_e($school_option['school_code']); ?>" <?= strtoupper((string)($_POST['school_code'] ?? '')) === $school_option['school_code'] ? 'selected' : ''; ?>><?= school_e($school_option['school_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <label class="field-label" for="username">Username</label>
            <input type="text" id="username" name="username" placeholder="Enter your username" value="<?= school_e((string)($_POST['username'] ?? '')); ?>" required autocomplete="username">
            <label class="field-label" for="password">Password</label>
            <input type="password" id="password" name="password" placeholder="Enter your password" required autocomplete="current-password">
            <button class="login-submit" type="submit" name="login" value="1">Continue to Login</button>
        </form>
        <p class="help-text" id="login-help"></p>
        <button class="back-to-portals" id="back-to-portals" type="button">Choose a different login portal</button>
    </section>
</main>
<footer class="site-footer" id="contact"><p>For login assistance, please contact your school administrator.</p><?= school_e(school_setting('app_name', APP_NAME)); ?> · Version 0.1.0</footer>
<script>
(function(){
    var cards=document.querySelectorAll('.portal-card');
    var typeInput=document.getElementById('portal-type');
    var title=document.getElementById('login-title');
    var hint=document.getElementById('login-hint');
    var help=document.getElementById('login-help');
    var panel=document.getElementById('login');
    var grid=document.querySelector('.portal-grid');
    var intro=document.querySelector('.intro');
    var schoolSelect=document.getElementById('school_code');
    var portalScreen=document.getElementById('portal-screen');
    var homeScreen=document.getElementById('home-screen');
    var footer=document.getElementById('contact');
    function showLogins(){
        homeScreen.style.display='none';
        portalScreen.classList.add('is-active');
        footer.classList.add('is-active');
        if(!details[typeInput.value]){
            grid.classList.remove('is-hidden');
            intro.classList.remove('is-hidden');
        }
    }
    function showHome(){
        portalScreen.classList.remove('is-active');
        footer.classList.remove('is-active');
        homeScreen.style.display='block';
        panel.classList.remove('is-active');
        grid.classList.remove('is-hidden');
        intro.classList.remove('is-hidden');
        typeInput.value='';
        cards.forEach(function(card){card.setAttribute('aria-pressed','false');});
        document.getElementById('password').value='';
    }
    var details={
        admin:['Admin Login','Sign in with your school administrator account.','Use the administrator username and password provided by your school.'],
        student:['Student Login','Sign in with your student account.','If no account was created, use your admission number and date of birth as DDMMYYYY.'],
        teacher:['Teacher Login','Sign in with your teacher account.','If no account was created, use your mobile number and date of birth as DDMMYYYY.'],
        school:['School Login','Choose your school, then sign in with your school account.','Enter the login details provided by your school.']
    };
    function selectPortal(portal){
        if(!details[portal])return;
        typeInput.value=portal;
        title.textContent=details[portal][0];
        hint.textContent=details[portal][1];
        help.textContent=details[portal][2];
        cards.forEach(function(card){card.setAttribute('aria-pressed','false');});
        grid.classList.add('is-hidden');
        intro.classList.add('is-hidden');
        panel.classList.add('is-active');
        if(schoolSelect){
            var superAdminOption=schoolSelect.querySelector('[data-superadmin-option]');
            if(superAdminOption){
                superAdminOption.hidden=portal!=='admin';
                superAdminOption.disabled=portal!=='admin';
                if(portal!=='admin'&&schoolSelect.value===superAdminOption.value)schoolSelect.value='';
            }
        }
        document.getElementById('username').focus();
    }
    cards.forEach(function(card){card.addEventListener('click',function(){selectPortal(card.getAttribute('data-portal'));});});
    document.getElementById('back-to-portals').addEventListener('click',function(){
        panel.classList.remove('is-active');
        grid.classList.remove('is-hidden');
        intro.classList.remove('is-hidden');
        typeInput.value='';
        cards.forEach(function(card){card.setAttribute('aria-pressed','false');});
        document.getElementById('password').value='';
    });
    document.getElementById('show-logins').addEventListener('click',showLogins);
    document.getElementById('back-to-home').addEventListener('click',showHome);
    document.getElementById('home-link').addEventListener('click',function(event){
        event.preventDefault();
        showHome();
    });
    if(details[typeInput.value]){
        showLogins();
        selectPortal(typeInput.value);
    }
})();
</script>
</body>
</html>
