<?php
/**
 * Admin password reset (issue #84).
 *
 * Two stages, both handled here:
 *   1. Request stage  - admin submits their username/email, we email a one-time link.
 *   2. Reset stage     - admin follows the link (?token=...) and sets a new password.
 *
 * Security notes:
 *   - Only a SHA-256 hash of the token is stored; the raw token lives only in the email link.
 *   - Tokens expire after 60 minutes and are single-use (cleared on success).
 *   - The request stage always shows the same generic message to avoid user/email enumeration.
 */
session_start();
require_once '../config.php';
require_once __DIR__ . '/../vendor/autoload.php';

// Already logged in? No reason to be here.
if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header("Location: dashboard.php");
    exit;
}

const RESET_TTL_MINUTES = 60;
const GENERIC_REQUEST_MSG = "If an account with a registered email exists for that identifier, a password reset link has been sent. Please check your inbox.";

$error = '';
$success = '';
$mode = 'request';          // 'request' | 'reset'
$rawToken = trim($_GET['token'] ?? $_POST['token'] ?? '');

/**
 * Resolves an admin row from a raw reset token (valid + unexpired), or null.
 */
function findAdminByResetToken(PDO $pdo, string $rawToken) {
    if ($rawToken === '') {
        return null;
    }
    $tokenHash = hash('sha256', $rawToken);
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT id, username FROM admin_users WHERE reset_token_hash = ? AND reset_expires_at IS NOT NULL AND reset_expires_at > ?");
    $stmt->execute([$tokenHash, $now]);
    return $stmt->fetch() ?: null;
}

/**
 * Records a password reset event in the audit log.
 *
 * log_audit_action() deliberately writes nothing when there is no admin in the
 * session, and nobody is ever logged in on this page, so calling it here is a
 * silent no-op. Password resets are exactly the events the audit trail exists
 * for, so write the row directly instead.
 */
function logResetAudit(PDO $pdo, string $action, string $username) {
    $stmt = $pdo->prepare("INSERT INTO audit_logs (admin_username, action_type, details) VALUES (?, ?, ?)");
    $stmt->execute([
        substr($username, 0, 50),
        substr($action, 0, 50),
        substr('Self-service password reset from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown IP'), 0, 255),
    ]);
}

if ($rawToken !== '') {
    $mode = 'reset';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    // ---- Stage 1: request a reset link ----
    if ($action === 'request_reset') {
        $identifier = trim($_POST['identifier'] ?? '');

        if ($identifier === '') {
            $error = __('admin.forgot-password.error.empty-identifier');
        } else {
            $stmt = $pdo->prepare("SELECT id, username, email, role, organization_id FROM admin_users WHERE username = ? OR email = ?");
            $stmt->execute([$identifier, $identifier]);
            $admin = $stmt->fetch();

            if ($admin && !empty($admin['email'])) {
                // Generate a one-time token; store only its hash.
                $token = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $token);
                $expiresAt = date('Y-m-d H:i:s', time() + (RESET_TTL_MINUTES * 60));

                $upd = $pdo->prepare("UPDATE admin_users SET reset_token_hash = ?, reset_expires_at = ? WHERE id = ?");
                $upd->execute([$tokenHash, $expiresAt, $admin['id']]);

                $resetUrl = adminPortalBaseUrl() . '/admin/forgot_password.php?token=' . urlencode($token);
                // Best-effort send; we still show the generic message regardless of the result.
                $adminOrg = ($admin['role'] ?? '') === 'super_admin' ? null : get_organization($pdo, (int)($admin['organization_id'] ?? 0));
                sendAdminResetEmail($admin['email'], $admin['username'], $resetUrl, $pdo, $adminOrg);
                logResetAudit($pdo, 'Password Reset Requested', $admin['username']);
            }

            // Same message whether or not the account/email existed (no enumeration).
            $success = __('admin.forgot-password.msg.generic-sent');
            $mode = 'request';
        }

    // ---- Stage 2: set a new password using the token ----
    } elseif ($action === 'do_reset') {
        $mode = 'reset';
        $admin = findAdminByResetToken($pdo, $rawToken);
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (!$admin) {
            $error = __('admin.forgot-password.error.invalid-expired');
            $mode = 'request';
        } elseif (strlen($newPassword) < 6) {
            $error = __('admin.forgot-password.error.short-password');
        } elseif ($newPassword !== $confirmPassword) {
            $error = __('admin.forgot-password.error.mismatch-password');
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE admin_users SET password_hash = ?, reset_token_hash = NULL, reset_expires_at = NULL WHERE id = ?");
            $upd->execute([$newHash, $admin['id']]);
            logResetAudit($pdo, 'Password Reset Completed', $admin['username']);

            $success = __('admin.forgot-password.msg.success-reset');
            $mode = 'done';
        }
    }
}

// For a fresh GET with a token, validate it up-front so we can show a clear error.
if ($mode === 'reset' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!findAdminByResetToken($pdo, $rawToken)) {
        $error = __('admin.forgot-password.error.invalid-expired');
        $mode = 'request';
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="icon" type="image/png" href="../assets/DCW_logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= __e('admin.forgot-password.page-title') ?></title>
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <?php i18n_lang_switcher_css(); ?>
    <style>
        body { font-family: sans-serif; background: #f4f5f7; display: flex; justify-content: center; align-items: center; min-height: 100vh; margin: 0; position: relative; }
        .lang-switcher-container { position: absolute; top: 20px; right: 20px; }
        .login-card { background: white; padding: 30px; border-radius: 8px; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1); width: 100%; max-width: 400px; box-sizing: border-box; }
        .login-card h2 { margin-top: 0; margin-bottom: 8px; text-align: center; color: #333; }
        .subtitle { text-align: center; color: #777; font-size: 13px; margin-bottom: 20px; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; color: #555; font-size: 14px; }
        .form-group input { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        .btn { width: 100%; padding: 10px; background: #106b9a; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 16px; margin-top: 10px; font-weight: bold; transition: background-color 0.2s; }
        .btn:hover { background: #0c567a; }
        .error { color: #d9534f; background-color: #f9f2f2; padding: 10px; border-radius: 4px; margin-bottom: 15px; font-size: 14px; text-align: center; }
        .success { color: #256d2c; background-color: #eef8ee; padding: 10px; border-radius: 4px; margin-bottom: 15px; font-size: 14px; text-align: center; }
        .link-row { text-align: center; margin-top: 18px; font-size: 13px; }
        .link-row a { color: #106b9a; text-decoration: none; }
        .link-row a:hover { text-decoration: underline; }
        .password-wrapper { position: relative; display: block; }
        .password-toggle { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; color: #64748b; padding: 0; display: flex; align-items: center; }
    </style>
</head>

<body>
    <div class="lang-switcher-container">
        <?php i18n_lang_switcher(); ?>
    </div>
    <div class="login-card">
        <div style="text-align: center; margin-bottom: 10px;">
            <img src="../assets/DCW_logo.png" alt="DCW Logo"
                style="height: 90px; background: white; padding: 5px; border-radius: 50%; box-shadow: 0 4px 10px rgba(0,0,0,0.1);">
        </div>

        <?php if ($error): ?>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <?php if ($mode === 'done'): ?>
            <h2><?= __e('admin.forgot-password.heading.reset') ?></h2>
            <div class="link-row"><a href="login.php">&larr; <?= __e('admin.forgot-password.back-to-login') ?></a></div>

        <?php elseif ($mode === 'reset'): ?>
            <h2><?= __e('admin.forgot-password.heading.reset') ?></h2>
            <p class="subtitle"><?= __e('admin.forgot-password.subtitle.reset', ['username' => htmlspecialchars($admin['username'] ?? '')]) ?></p>
            <form method="POST" action="forgot_password.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                <input type="hidden" name="action" value="do_reset">
                <input type="hidden" name="token" value="<?= htmlspecialchars($rawToken) ?>">
                <div class="form-group">
                    <label><?= __e('admin.forgot-password.label.new-password') ?></label>
                    <div class="password-wrapper">
                        <input type="password" name="new_password" id="np" required minlength="6" placeholder="<?= __e('admin.forgot-password.placeholder.new-password') ?>">
                        <button type="button" class="password-toggle" onclick="tp('np')"><svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg></button>
                    </div>
                </div>
                <div class="form-group">
                    <label><?= __e('admin.forgot-password.label.confirm-password') ?></label>
                    <div class="password-wrapper">
                        <input type="password" name="confirm_password" id="cp" required minlength="6" placeholder="<?= __e('admin.forgot-password.placeholder.confirm-password') ?>">
                        <button type="button" class="password-toggle" onclick="tp('cp')"><svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg></button>
                    </div>
                </div>
                <button type="submit" class="btn"><?= __e('admin.forgot-password.submit.reset') ?></button>
            </form>

        <?php else: /* request */ ?>
            <h2><?= __e('admin.forgot-password.heading.request') ?></h2>
            <p class="subtitle"><?= __e('admin.forgot-password.subtitle.request') ?></p>
            <form method="POST" action="forgot_password.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                <input type="hidden" name="action" value="request_reset">
                <div class="form-group">
                    <label><?= __e('admin.forgot-password.label.identifier') ?></label>
                    <input type="text" name="identifier" required autofocus placeholder="<?= __e('admin.forgot-password.placeholder.identifier') ?>">
                </div>
                <button type="submit" class="btn"><?= __e('admin.forgot-password.submit.request') ?></button>
            </form>
            <div class="link-row"><a href="login.php">&larr; <?= __e('admin.forgot-password.back-to-login') ?></a></div>
        <?php endif; ?>
    </div>
    <script>function tp(id){const i=document.getElementById(id);i.type=i.type==='password'?'text':'password';}</script>
</body>

</html>
