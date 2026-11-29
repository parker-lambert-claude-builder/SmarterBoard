<?php
/** The second step of signing up with an email and password: enter the six-digit code that was emailed. The account is made when it is right. */
declare(strict_types=1);
require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/signup.php';
require_once __DIR__ . '/../../src/page.php';

header('Cache-Control: no-store');
$pdo = null;
try { $pdo = mb_db(); } catch (Throwable $t) { /* handled below */ }
$token   = (string) ($_COOKIE[MB_SIGNUP_COOKIE] ?? '');
$pending = $pdo ? mb_signup_pending($pdo, $token) : null;
$base    = mb_base_path();
$clear   = static fn () => setcookie(MB_SIGNUP_COOKIE, '', ['expires' => 1, 'path' => mb_base_path(), 'secure' => mb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
$error   = null;
$notice  = null;
if ($pdo && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!mb_csrf_ok((string) ($_POST['csrf'] ?? ''))) {
            throw new MbAccountError('Your session form expired. Please try again.');
        }
        switch ((string) ($_POST['act'] ?? '')) {
            case 'verify':
                $next = mb_safe_next((string) ($pending['next_url'] ?? ''));
                $id   = mb_signup_verify($pdo, $token, (string) ($_POST['code'] ?? ''));
                mb_create_session($pdo, $id);
                $clear();
                header('Location: ' . $next, true, 303);
                exit;
            case 'resend':
                mb_signup_resend($pdo, $token);
                $notice = 'A new code is on its way. The old one no longer works.';
                $pending = mb_signup_pending($pdo, $token);
                break;
            case 'cancel':
                mb_signup_cancel($pdo, $token);
                $clear();
                header('Location: ' . $base . 'register/', true, 303);
                exit;
            default:
                throw new MbAccountError('Unknown action.');
        }
    } catch (MbAccountError $x) {
        $error = $x->getMessage();
        $pending = $pdo ? mb_signup_pending($pdo, $token) : null;          // a cancelled or expired sign-up is gone
    }
}
if (!$pending && !$error) {
    header('Location: ' . $base . 'register/', true, 303);
    exit;
}
$csrf = mb_csrf_token();
mb_page_start('Check your email', 'public', ['layout' => 'form']);
?>
  <h1>Check your email</h1>
<?php if (!$pending): ?>
  <p class="error" role="alert"><?= mb_e((string) $error) ?></p>
  <p><a href="<?= mb_e($base) ?>register/">Start again</a></p>
<?php else: ?>
  <p>We sent a six-digit code to <strong><?= mb_e((string) $pending['email']) ?></strong>. Enter it here to create your account. It lasts 15 minutes.</p>
<?php if ($notice): ?><p class="notice" role="status"><?= mb_e($notice) ?></p><?php endif; ?>
<?php if ($error): ?><p class="error" role="alert"><?= mb_e($error) ?></p><?php endif; ?>
  <form method="post" action="./">
    <input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="act" value="verify">
    <label>Six-digit code <input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="9" spellcheck="false" autofocus></label>
    <button type="submit">Create account</button>
  </form>
  <div class="verify-actions">
    <form method="post" action="./"><input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="act" value="resend"><button type="submit" class="quiet">Send a new code</button></form>
    <form method="post" action="./"><input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="act" value="cancel"><button type="submit" class="quiet">Use a different email</button></form>
  </div>
  <p class="aside">It can take a minute to arrive. Check your spam folder too.</p>
<?php endif; ?>
<?php mb_page_end();
