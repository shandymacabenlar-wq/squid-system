<?php
require_once 'db.php';
require_once 'includes/functions.php';

// Already signed in? Go straight to the app.
if (!empty($_SESSION['user_id'])) {
    redirect('index.php');
}

$error = '';
$username = '';
$flashes = pull_flashes();

// Simple in-session throttle: 5 failed tries, then a short cool-down.
$_SESSION['login_attempts'] = $_SESSION['login_attempts'] ?? 0;
$_SESSION['login_locked_until'] = $_SESSION['login_locked_until'] ?? 0;
$lockedFor = max(0, (int) $_SESSION['login_locked_until'] - time());

if (is_post()) {
    verify_csrf();

    $username = trim($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if ($lockedFor > 0) {
        $error = "Too many attempts. Please wait {$lockedFor} seconds and try again.";
    } elseif ($username === '' || $password === '') {
        $error = 'Please enter both your username and password.';
    } else {
        $stmt = $conn->prepare("SELECT id, full_name, username, password, role FROM users WHERE username = ? LIMIT 1");
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row && password_verify($password, $row['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id']   = (int) $row['id'];
            $_SESSION['full_name'] = $row['full_name'];
            $_SESSION['username']  = $row['username'];
            $_SESSION['role']      = $row['role'];
            unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);

            flash('success', 'Welcome back, ' . $row['full_name'] . '!');
            redirect('index.php');
        }

        $_SESSION['login_attempts']++;

        if ($_SESSION['login_attempts'] >= 5) {
            $_SESSION['login_locked_until'] = time() + 30;
            $_SESSION['login_attempts'] = 0;
            $error = 'Too many failed attempts. Please wait 30 seconds and try again.';
        } else {
            $error = $row ? 'Incorrect password. Please try again.' : 'No account found with that username.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In · Squid System</title>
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
                <h2>Fresh catch.<br><span>Smart inventory.</span></h2>
                <p>Track every squid, ingredient and peso in one place — from the boat to the kitchen to the counter.</p>
                <div class="auth-features">
                    <span class="auth-feature"><i class="fa-solid fa-boxes-stacked"></i> Stock tracking</span>
                    <span class="auth-feature"><i class="fa-solid fa-arrows-rotate"></i> Auto-deduction</span>
                    <span class="auth-feature"><i class="fa-solid fa-chart-line"></i> Income reports</span>
                </div>
            </div>
        </section>

        <section class="auth-form-panel">
            <div class="brand">
                <div class="brand-logo"><i class="fa-solid fa-utensils"></i></div>
                <div>
                    <div class="brand-name">SQUID<span>SYSTEM</span></div>
                    <div class="brand-sub">Isle Catch Eatery</div>
                </div>
            </div>

            <h1 class="auth-title">Welcome back</h1>
            <p class="auth-sub">Sign in to manage stock and daily income.</p>

            <?php if ($error): ?>
                <div class="alert alert-error" style="margin-top:20px">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <span><?= e($error) ?></span>
                </div>
            <?php endif; ?>

            <?php foreach ($flashes as $f): ?>
                <div class="alert <?= $f['type'] === 'error' ? 'alert-error' : 'alert-success' ?>" style="margin-top:20px">
                    <i class="fa-solid <?= $f['type'] === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check' ?>"></i>
                    <span><?= e($f['message']) ?></span>
                </div>
            <?php endforeach; ?>

            <form method="POST" class="auth-form" novalidate>
                <?= csrf_field() ?>

                <div class="field">
                    <label for="username">Username</label>
                    <div class="input-group">
                        <span class="prefix"><i class="fa-solid fa-user"></i></span>
                        <input class="input" type="text" id="username" name="username" value="<?= e($username) ?>"
                               placeholder="Enter your username" autocomplete="username" required autofocus>
                    </div>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="input-group">
                        <span class="prefix"><i class="fa-solid fa-lock"></i></span>
                        <input class="input" type="password" id="password" name="password"
                               placeholder="Enter your password" autocomplete="current-password" required
                               style="padding-right:44px">
                        <button type="button" data-toggle-password="#password"
                                aria-label="Show password"
                                style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:none;border:0;color:var(--muted);cursor:pointer;padding:8px">
                            <i class="fa-solid fa-eye"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block" style="padding:13px">
                    <i class="fa-solid fa-arrow-right-to-bracket"></i> Sign In
                </button>
            </form>

            <div class="auth-footer">
                New staff member? <a href="register.php">Create an account</a>
            </div>
        </section>
    </div>
</body>
</html>
