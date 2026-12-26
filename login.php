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
    $selected_role = (string)($_POST['role'] ?? '');
    $login_conn = $master_conn;
    $school_valid = in_array($selected_role, array('admin', 'teacher', 'student', 'parent', 'super_admin'), true);
    $user = null;
    $is_super_admin = $school_registry_available && $school_code === ERP_SUPER_ADMIN_CODE;
    if (!$school_valid) {
        $message = 'Select your role to continue.';
    } elseif (($selected_role === 'super_admin') !== $is_super_admin && $school_registry_available) {
        $school_valid = false;
        $message = $selected_role === 'super_admin'
            ? 'Select the Super Admin Portal.'
            : 'Select your school, not the Super Admin Portal.';
    }

    if ($school_valid && $is_super_admin) {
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
    } elseif ($school_valid && $school_registry_available) {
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
        $expected_login_role = array(
            'admin' => 'Admin',
            'teacher' => 'Teacher',
            'student' => 'Student',
            'parent' => 'Parent',
            'super_admin' => 'Super Admin'
        );
        if (!isset($expected_login_role[$selected_role]) || $account_type !== $expected_login_role[$selected_role]) {
            $user = null;
            $message = 'These login details do not match the selected role and school. Check your selections and try again.';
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

<title><?= school_e(school_setting('app_name', APP_NAME)); ?> - Smart School Management System</title>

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
.home-screen{min-height:calc(100vh - 78px);background:linear-gradient(180deg,rgba(247,250,255,.98),rgba(241,247,253,.94))}
.home-screen.is-hidden{display:none}
.home-content{max-width:1200px;margin:0 auto;padding:38px 24px 60px}
.home-hero{min-height:460px;display:grid;grid-template-columns:1.02fr .98fr;overflow:hidden;border:1px solid rgba(224,232,244,.9);border-radius:26px;background:rgba(255,255,255,.93);box-shadow:0 20px 60px rgba(27,49,85,.12)}
.hero-copy{align-self:center;padding:48px 42px 48px 52px;background:rgba(255,255,255,.97)}
.hero-kicker{display:inline-flex;align-items:center;gap:8px;margin-bottom:18px;padding:8px 13px;border:1px solid #dbe8fb;border-radius:99px;background:#f0f6ff;color:#1d5c9e;font-size:12px;font-weight:800;letter-spacing:.06em;text-transform:uppercase}
.hero-kicker::before{width:8px;height:8px;border-radius:50%;background:#27a66d;content:""}
.hero-copy h1{margin:0;color:#173b69;font-size:clamp(34px,4.2vw,53px);line-height:1.08;letter-spacing:-.045em}
.hero-copy h1 span{color:#21824f}
.hero-tagline{margin:19px 0 13px;color:#23466f;font-size:18px;font-weight:750;line-height:1.5}
.hero-copy>p{margin:0;color:#596b82;font-size:15px;line-height:1.75}
.hero-highlight{margin-top:18px;padding:14px 16px;border-left:4px solid #2b9b62;border-radius:0 12px 12px 0;background:#eef8f1;color:#24533a;font-size:14px;font-weight:700;line-height:1.55}
.hero-actions{display:flex;flex-wrap:wrap;align-items:center;gap:14px;margin-top:24px}
.hero-cta{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 22px;border:0;border-radius:11px;background:#2367bd;color:#fff;text-decoration:none;font-size:14px;font-weight:800;cursor:pointer;box-shadow:0 8px 18px rgba(35,103,189,.22)}
.hero-cta:hover{background:#194f96;color:#fff}
.hero-note{color:#65758b;font-size:12px}
.hero-image{min-height:460px;background:#eaf4fb url("<?= school_e(BASE_URL . '/uploads/branding/' . rawurlencode(basename(school_setting('login_background', 'educare-erp-login-background.png')))); ?>") center right / cover no-repeat}
.home-section{padding:62px 6px 0;scroll-margin-top:24px}
.section-heading{max-width:760px;margin:0 auto 28px;text-align:center}
.section-heading h2{margin:0 0 10px;color:#173b69;font-size:clamp(26px,3vw,36px);letter-spacing:-.03em}
.section-heading p{margin:0;color:#65758b;font-size:15px;line-height:1.7}
.feature-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
.feature-card{min-height:174px;padding:22px;border:1px solid #e2e9f2;border-radius:17px;background:rgba(255,255,255,.94);box-shadow:0 8px 24px rgba(32,52,82,.06)}
.feature-icon{width:42px;height:42px;display:grid;place-items:center;margin-bottom:14px;border-radius:13px;background:#e9f3ff;color:#2367bd;font-size:20px;font-weight:800}
.feature-card:nth-child(2) .feature-icon{background:#e6f7ef;color:#228555}
.feature-card:nth-child(3) .feature-icon{background:#fff3db;color:#bb7a0b}
.feature-card:nth-child(4) .feature-icon{background:#f1ecff;color:#674dc7}
.feature-card h3{margin:0 0 8px;color:#203b5a;font-size:16px}
.feature-card p{margin:0;color:#68788e;font-size:13px;line-height:1.6}
.home-about{margin-top:28px;padding:27px 30px;border:1px solid #dce9f7;border-radius:18px;background:rgba(245,250,255,.94);color:#526780;font-size:14px;line-height:1.8}
.home-about strong{color:#1d4779}
.about-title{text-align:center;margin-bottom:12px;color:#173b69;font-size:clamp(25px,3vw,34px);letter-spacing:-.025em}
.about-lead{max-width:900px;margin:0 auto 28px;text-align:center;font-size:15px;line-height:1.85}
.about-subheading{margin:26px 0 14px;color:#173b69;font-size:21px}
.about-experience-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.experience-card{padding:19px;border:1px solid #e0e9f4;border-radius:14px;background:rgba(255,255,255,.95)}
.experience-card h4{margin:0 0 9px;color:#234c78;font-size:15px;line-height:1.5}
.experience-card p{margin:0;color:#596b82;font-size:13px;line-height:1.7}
.vision-card{margin-top:22px;padding:22px;border-radius:14px;background:linear-gradient(120deg,#173b69,#2464a0);color:#fff}
.vision-card h3{margin:0 0 8px;font-size:18px}
.vision-card blockquote{margin:0 0 8px;font-size:21px;font-weight:800}
.vision-card p{margin:0;color:#e1edf9;font-size:13px;line-height:1.7}
.home-contact{margin-top:28px;padding:30px;border-radius:18px;background:#173b69;color:#fff;text-align:center;scroll-margin-top:24px}
.home-contact h2{margin:0 0 8px;font-size:24px}
.home-contact p{margin:0 auto 18px;color:#dce9f8;font-size:14px}
.home-contact .hero-cta{background:#fff;color:#1d5b9e;box-shadow:none}
.home-screen.is-hidden{display:none}
.page{display:none;max-width:680px;margin:0 auto;padding:62px 24px 72px}
.page.is-active{display:block}
.intro{text-align:center;margin:0 auto 24px}
.eyebrow{display:inline-flex;padding:8px 14px;border-radius:99px;background:#eeecff;color:#5344d7;font-size:12px;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.intro h1{margin:17px 0 10px;font-size:clamp(30px,4vw,46px);letter-spacing:-.04em}
.intro p{margin:0;color:#65728b;font-size:16px}
.login-panel{max-width:570px;margin:0 auto;padding:28px 32px;border:1px solid #e8ebf4;border-radius:18px;background:#fff;box-shadow:0 15px 40px rgba(34,48,82,.08)}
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
@media(max-width:900px){.page{padding-top:44px}}
@media(max-width:900px){.home-content{padding:28px 20px 46px}.home-hero{grid-template-columns:1fr .8fr;min-height:420px}.hero-copy{padding:36px 26px}.hero-image{min-height:420px}.feature-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:900px){.about-experience-grid{grid-template-columns:1fr}}
@media(max-width:600px){.site-nav{height:auto;min-height:70px;padding:10px 16px;flex-wrap:wrap}.nav-links{width:100%;gap:20px;overflow-x:auto;padding:9px 0 3px;justify-content:flex-start}.nav-links a:not(.get-started){display:block;white-space:nowrap}.nav-links .get-started{order:-1;padding:9px 12px;white-space:nowrap}.brand{font-size:16px}.brand img{width:36px;height:36px}.page{padding:36px 16px 48px}.login-panel{padding:23px 19px}}
@media(max-width:600px){.home-content{padding:18px 14px 38px}.home-hero{grid-template-columns:1fr;min-height:0}.hero-copy{padding:30px 23px}.hero-copy h1{font-size:37px}.hero-tagline{font-size:16px}.hero-copy>p{font-size:14px}.hero-image{min-height:230px;background-position:right center}.home-section{padding-top:42px}.feature-grid{grid-template-columns:1fr 1fr;gap:10px}.feature-card{min-height:0;padding:16px}.feature-card p{font-size:12px}.home-about{padding:20px;margin-top:18px;font-size:13px}.home-contact{padding:25px 18px;margin-top:20px}}
@media(max-width:380px){.site-nav{padding-right:12px;padding-left:12px}.brand{gap:7px;font-size:14px}.brand img{width:32px;height:32px}.nav-links{min-width:0;max-width:100%;gap:16px}.nav-links .get-started{padding:8px 10px;font-size:12px}.home-content{padding:12px 10px 30px}.hero-copy{padding:26px 18px}.hero-copy h1{font-size:clamp(25px,9vw,34px);overflow-wrap:anywhere}.hero-tagline{font-size:15px}.hero-image{min-height:190px}.feature-grid{grid-template-columns:1fr}.feature-card{padding:13px}.feature-card h3{font-size:14px}}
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
<main class="home-screen<?= isset($_POST['login']) ? ' is-hidden' : ''; ?>" id="home-screen" aria-label="Home">
    <div class="home-content">
        <section class="home-hero">
            <div class="hero-copy">
                <span class="hero-kicker">The smart school management system</span>
                <h1>Transform your institution with <span><?= school_e(school_setting('app_name', APP_NAME)); ?></span></h1>
                <p class="hero-tagline">Your complete smart school management system—analyze overall student performance in just one click.</p>
                <p>Say goodbye to endless paperwork and scattered spreadsheets. Bring your campus together in one intuitive platform for exam management, attendance and fee tracking, and real-time parent updates.</p>
                <div class="hero-highlight">Help teachers and principals make faster, data-informed decisions with a clear view of each learner's academic and co-curricular performance.</div>
                <div class="hero-actions">
                    <button class="hero-cta" id="hero-get-started" type="button">Get Started</button>
                    <span class="hero-note">One platform for your school community</span>
                </div>
            </div>
            <div class="hero-image" role="img" aria-label="EduCare ERP school management background"></div>
        </section>
        <section class="home-section" id="features">
            <div class="section-heading">
                <h2>Everything your school needs, connected</h2>
                <p>Bring everyday school operations into one streamlined system and give staff and families a clearer picture of student progress.</p>
            </div>
            <div class="feature-grid">
                <article class="feature-card"><div class="feature-icon" aria-hidden="true">✓</div><h3>Smarter attendance</h3><p>Record attendance and make class participation easier to follow.</p></article>
                <article class="feature-card"><div class="feature-icon" aria-hidden="true">▤</div><h3>Smooth exam management</h3><p>Organize exams, marks and results in one connected workflow.</p></article>
                <article class="feature-card"><div class="feature-icon" aria-hidden="true">₹</div><h3>Fee tracking</h3><p>Keep fee records organized alongside other school information.</p></article>
                <article class="feature-card"><div class="feature-icon" aria-hidden="true">↗</div><h3>Student insights</h3><p>Review academic and co-curricular performance together to support each learner.</p></article>
            </div>
            <section class="home-about" id="about">
                <h2 class="about-title">Built by an Educator, Engineered by a Technologist</h2>
                <p class="about-lead"><strong>EDUCARE School Management App</strong> is a smart school management system designed and developed by <strong>Mohammad Imran (Master in Computer Applications — MCA)</strong>, bringing together deep technical expertise and <strong>over 16 years of real-world school experience</strong>.<br>Unlike generic software built by outside IT teams, EDUCARE ERP is shaped from the inside out—born from daily experience in classrooms, staff rooms, and administrative offices.</p>

                <h3 class="about-subheading">Why EDUCARE ERP Understands Schools Better</h3>
                <p>With <strong>5 years in Academics</strong> and <strong>11 years in School Administration</strong> across diverse educational institutions, Mohammad Imran has experienced firsthand the exact challenges principals, teachers, administrators, and parents face every single day.</p>
                <div class="about-experience-grid">
                    <article class="experience-card">
                        <h4>From the Academic Desk <span>(5 Years)</span></h4>
                        <p>A deep understanding of lesson planning, examination pressure, result compilation, and the need to evaluate each student's true potential—not just raw marks.</p>
                    </article>
                    <article class="experience-card">
                        <h4>From the Administrative Office <span>(11 Years)</span></h4>
                        <p>Complete mastery over admissions, fee management, staff coordination, parent communication, compliance records, and smooth daily campus operations.</p>
                    </article>
                    <article class="experience-card">
                        <h4>Backed by Technical Excellence <span>(MCA)</span></h4>
                        <p>Combining strong software engineering with practical institutional insight to create a fast, reliable, and user-friendly ERP that requires minimal training.</p>
                    </article>
                </div>
                <div class="vision-card">
                    <h3>Our Core Vision</h3>
                    <blockquote>“To put the entire school at your fingertips.”</blockquote>
                    <p>Every module in EDUCARE ERP—from conducting smooth online exams and managing parent communication to analyzing a student's overall performance in just one click—has been crafted with one goal: solving real school problems without unnecessary complexity.</p>
                </div>
            </section>
        </section>
        <section class="home-contact" id="contact">
            <h2>Ready to explore EduCare ERP?</h2>
            <p>Select your role and school, then sign in through one secure EduCare ERP portal.</p>
            <button class="hero-cta" id="home-contact-get-started" type="button">Sign In</button>
        </section>
    </div>
</main>
<main class="page<?= isset($_POST['login']) ? ' is-active' : ''; ?>" id="portal-screen">
    <section class="intro">
        <h1>Sign in to EduCare ERP</h1>
        <p>Select your role and school, then enter your login details.</p>
    </section>
    <section id="login" class="login-panel" aria-live="polite">
        <h2>Welcome back</h2>
        <p class="panel-hint">Access your school account securely.</p>
        <?php if (!$school_registry_available && isset($_POST['login'])): ?>
            <div class="setup-message">Super Admin login is not initialized. Import database/migrations/023_super_admin_control_plane.sql and configure the control database.</div>
        <?php endif; ?>
        <?php if ($message !== ''): ?><div class="error"><?= school_e($message); ?></div><?php endif; ?>
        <form method="post" autocomplete="on">
            <label class="field-label" for="role">Role</label>
            <select name="role" id="role" required>
                <option value="">Select your role</option>
                <option value="admin" <?= ($_POST['role'] ?? '') === 'admin' ? 'selected' : ''; ?>>Administrator</option>
                <option value="teacher" <?= ($_POST['role'] ?? '') === 'teacher' ? 'selected' : ''; ?>>Teacher</option>
                <option value="student" <?= ($_POST['role'] ?? '') === 'student' ? 'selected' : ''; ?>>Student</option>
                <option value="parent" <?= ($_POST['role'] ?? '') === 'parent' ? 'selected' : ''; ?>>Parent</option>
                <option value="super_admin" <?= ($_POST['role'] ?? '') === 'super_admin' ? 'selected' : ''; ?>>Super Admin</option>
            </select>
            <p class="help-text" id="role-help">Choose whether you are signing in as an administrator, teacher, student, parent, or Super Admin.</p>
            <?php if ($school_registry_available): ?>
                <label class="field-label" for="school_code">School or portal</label>
                <select name="school_code" id="school_code" required>
                    <option value="">Select your school</option>
                    <option value="<?= school_e(ERP_SUPER_ADMIN_CODE); ?>" data-superadmin-option="1" <?= ($_POST['role'] ?? '') !== 'super_admin' ? 'hidden disabled' : ''; ?> <?= strtoupper((string)($_POST['school_code'] ?? '')) === ERP_SUPER_ADMIN_CODE ? 'selected' : ''; ?>>Super Admin Portal</option>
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
        <p class="help-text">If no login account was created for you, students can use their admission number and date of birth as DDMMYYYY; employees can use their mobile number and date of birth as DDMMYYYY. Otherwise, use the login ID and password provided by your school administrator.</p>
        <button class="back-to-portals" id="back-to-home" type="button">Back to Home</button>
    </section>
</main>
<footer class="site-footer<?= isset($_POST['login']) ? ' is-active' : ''; ?>" id="portal-contact"><p>For login assistance, please contact your school administrator.</p><?= school_e(school_setting('app_name', APP_NAME)); ?> · Version 0.1.0</footer>
<script>
(function(){
    var portalScreen=document.getElementById('portal-screen');
    var homeScreen=document.getElementById('home-screen');
    var roleSelect=document.getElementById('role');
    var schoolSelect=document.getElementById('school_code');
    function showLogins(){
        homeScreen.classList.add('is-hidden');
        portalScreen.classList.add('is-active');
        document.getElementById('portal-contact').classList.add('is-active');
        document.getElementById('role').focus();
    }
    function showHome(){
        portalScreen.classList.remove('is-active');
        document.getElementById('portal-contact').classList.remove('is-active');
        homeScreen.classList.remove('is-hidden');
        document.getElementById('password').value='';
    }
    function updateSchoolOptions(){
        if(!schoolSelect)return;
        var superAdminOption=schoolSelect.querySelector('[data-superadmin-option]');
        if(!superAdminOption)return;
        var isSuperAdmin=roleSelect.value==='super_admin';
        superAdminOption.hidden=!isSuperAdmin;
        superAdminOption.disabled=!isSuperAdmin;
        if(isSuperAdmin){
            schoolSelect.value=superAdminOption.value;
        }else if(schoolSelect.value===superAdminOption.value){
            schoolSelect.value='';
        }
    }
    document.getElementById('show-logins').addEventListener('click',showLogins);
    document.getElementById('hero-get-started').addEventListener('click',showLogins);
    document.getElementById('home-contact-get-started').addEventListener('click',showLogins);
    document.querySelectorAll('.nav-links a[href*="#about"],.nav-links a[href*="#features"],.nav-links a[href*="#contact"]').forEach(function(link){
        link.addEventListener('click',function(event){
            event.preventDefault();
            showHome();
            var target=document.querySelector(link.hash);
            if(target)target.scrollIntoView({behavior:'smooth',block:'start'});
        });
    });
    document.getElementById('home-link').addEventListener('click',function(event){
        event.preventDefault();
        showHome();
    });
    document.getElementById('back-to-home').addEventListener('click',showHome);
    roleSelect.addEventListener('change',updateSchoolOptions);
    updateSchoolOptions();
})();
</script>
</body>
</html>
