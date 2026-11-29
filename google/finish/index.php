<?php
/** A verified Google account with no Mashpad account yet: choose a name and a handle, and the account is made. */
declare(strict_types=1);
require_once __DIR__ . '/../../src/google.php';
require_once __DIR__ . '/../../src/page.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$pdo = null;
try { $pdo = mb_db(); } catch (Throwable $t) { /* handled below */ }
$pending = $pdo ? mb_google_pending($pdo, (string) ($_COOKIE[MB_GOOGLE_COOKIE] ?? '')) : null;
if (!$pdo || !$pending) {
    header('Location: ' . mb_base_path() . 'signin/?google=expired', true, 303);
    exit;
}
$next  = mb_safe_next((string) ($pending['next_url'] ?? ''));
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!mb_csrf_ok((string) ($_POST['csrf'] ?? ''))) {
            throw new MbAccountError('Your session form expired. Please try again.');
        }
        $id = mb_google_finish($pdo, $pending, (string) ($_POST['display_name'] ?? ''), (string) ($_POST['handle'] ?? ''));
        mb_create_session($pdo, $id);
        setcookie(MB_GOOGLE_COOKIE, '', ['expires' => 1, 'path' => mb_base_path(), 'secure' => mb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
        header('Location: ' . ($next !== '' ? $next : mb_base_path() . 'pads/'), true, 303);
        exit;
    } catch (MbAccountError $x) {
        $error = $x->getMessage();
    }
}
$csrf   = mb_csrf_token();
$name   = $_POST['display_name'] ?? (string) ($pending['name'] ?? '');
$handle = $_POST['handle'] ?? mb_google_suggest_handle($pdo, (string) $pending['email'], (string) ($pending['name'] ?? ''));
mb_page_start('Finish creating your account', 'public', ['layout' => 'form']);
?>
  <h1>Finish creating your account</h1>
  <p>You're signing up with Google as <strong><?= mb_e((string) $pending['email']) ?></strong>. Choose how you appear on pads.</p>
<?php if ($error): ?><p class="error" role="alert"><?= mb_e($error) ?></p><?php endif; ?>
  <form method="post" action="./">
    <input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>">
    <label>Your name <input name="display_name" required maxlength="80" autocomplete="name" value="<?= mb_e((string) $name) ?>"></label>
    <label>Handle <span class="hint">How you appear on pads. Letters, numbers, - and _; no need to type the @.</span>
      <span class="handle-field"><span class="handle-at" aria-hidden="true">@</span><input name="handle" required minlength="3" maxlength="41" spellcheck="false" autocapitalize="none" autocomplete="username" value="<?= mb_e((string) $handle) ?>"></span></label>
    <p class="hint">By creating an account you agree to the <a href="<?= mb_e(mb_base_path()) ?>terms/">Terms of Service</a> and the <a href="<?= mb_e(mb_base_path()) ?>privacy/">Privacy Policy</a>. Signing in with Google doesn't give Mashpad access to anything in your Google account beyond your name and email address.</p>
    <button type="submit">Create account</button>
  </form>
<?php mb_page_end();
