<?php
require_once 'db.php';
require_once 'includes/functions.php';

if (!empty($_SESSION['user_id'])) {
    redirect('index.php');
}

$error = '';
$success = '';
$full_name = '';
$username = '';

// The very first account becomes the store Manager; later sign-ups are Staff.
$userCount = (int) ($conn->query("SELECT COUNT(*) AS c FROM users")->fetch_assoc()['c'] ?? 0);
$firstUser = $userCount === 0;

if (is_post()) {
    verify_csrf();

    $full_name = trim($_POST['full_name'] ?? '');
    $username  = trim($_POST['username'] ?? '');
    $password  = (string) ($_POST['password'] ?? '');
    $confirm   = (string) ($_POST['confirm_password'] ?? '');
    $role      = $firstUser ? 'Manager' : 'Staff'; // never trust a posted role

    if ($full_name === '' || $username === '' || $password === '') {
        $error = 'Please fill in all fields.';
    } elseif (mb_strlen($full_name) < 2) {
        $error = 'Please enter your full name.';
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        $error = 'Username must be 3–50 characters and may only use letters, numbers, dot, dash or underscore.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirm) {
        $error = 'The two passwords do not match.';
    } else {
        $check = $conn->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $check->bind_param('s', $username);
        $check->execute();
        $exists = $check->get_result()->fetch_assoc();
        $check->close();

        if ($exists) {
            $error = 'That username is already taken.';
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $insert = $conn->prepare("INSERT INTO users (full_name, username, password, role) VALUES (?, ?, ?, ?)");
            $insert->bind_param('ssss', $full_name, $username, $hashed, $role);

            if ($insert->execute()) {
                $insert->close();
                flash('success', 'Account created! You can now sign in with your username.');
                redirect('login.php');
            }
            $insert->close();
            $error = 'Something went wrong while creating your account. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account · Squid System</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='.9em' font-size='90'%3E%F0%9F%A6%91%3C/text%3E%3C/svg%3E">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/app.css">
    <script src="assets/js/app.js" defer></script>
</head>
<body class="auth-body">
    <div class="auth-shell">
        <section class="auth-visual">
            <div class="visual-top">
                <div class="brand-logo"><i class="fa-solid fa-fish-fins"></i></div>
                <span class="visual-badge">Squid System</span>
            </div>
            <div>
                <h2>Join the crew.<br><span>Run the store.</span></h2>
                <p>Create your staff account to record catches, manage ingredients and serve orders with automatic stock deduction.</p>
                <div class="auth-features">
                    <span class="auth-feature"><i class="fa-solid fa-user-shield"></i> Secure accounts</span>
                    <span class="auth-feature"><i class="fa-solid fa-scale-balanced"></i> Accurate stock</span>
                    <span class="auth-feature"><i class="fa-solid fa-clock"></i> Live activity log</span>
                </div>
            </div>
        </section>

        <section class="auth-form-panel">
            <div class="brand">
                <div class="brand-logo"><i class="fa-solid fa-user-plus"></i></div>
                <div>
                    <div class="brand-name">CREATE<span>ACCOUNT</span></div>
                    <div class="brand-sub"><?= $firstUser ? 'First-run manager setup' : 'Staff registration' ?></div>
                </div>
            </div>

            <h1 class="auth-title">Create your account</h1>
            <p class="auth-sub">
                <?= $firstUser
                    ? 'This first account will be the store <strong>Manager</strong>.'
                    : 'New accounts are created with the <strong>Staff</strong> role.' ?>
            </p>

            <?php if ($error): ?>
                <div class="alert alert-error" style="margin-top:20px">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <span><?= e($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" class="auth-form" novalidate>
                <?= csrf_field() ?>

                <div class="field">
                    <label for="full_name">Full name</label>
                    <div class="input-group">
                        <span class="prefix"><i class="fa-solid fa-id-card"></i></span>
                        <input class="input" type="text" id="full_name" name="full_name" value="<?= e($full_name) ?>"
                               placeholder="e.g. Shandy Macabenlar" autocomplete="name" required>
                    </div>
                </div>

                <div class="field">
                    <label for="username">Username</label>
                    <div class="input-group">
                        <span class="prefix"><i class="fa-solid fa-user"></i></span>
                        <input class="input" type="text" id="username" name="username" value="<?= e($username) ?>"
                               placeholder="e.g. staff_01" autocomplete="username" required>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label for="password">Password</label>
                        <input class="input" type="password" id="password" name="password"
                               placeholder="Min. 6 characters" autocomplete="new-password" required>
                    </div>
                    <div class="field">
                        <label for="confirm_password">Confirm password</label>
                        <input class="input" type="password" id="confirm_password" name="confirm_password"
                               placeholder="Repeat password" autocomplete="new-password" required>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block" style="padding:13px">
                    <i class="fa-solid fa-user-plus"></i> Create Account
                </button>
            </form>

            <div class="auth-footer">
                Already have an account? <a href="login.php">Sign in</a>
            </div>
        </section>
    </div>
</body>
</html>
