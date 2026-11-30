<?php
/** Storage: an account owner connects their Google Drive, so Mashpad can make a "Mashpad" folder there. A Plus feature. */
declare(strict_types=1);
require_once __DIR__ . '/../src/drive.php';
require_once __DIR__ . '/../src/page.php';

header('Cache-Control: no-store');
$pdo = null;
try { $pdo = mb_db(); } catch (Throwable $t) { /* handled below */ }
$user = $pdo ? mb_current_user() : null;
$base = mb_base_path();
if (!$user) {
    header('Location: ' . $base . 'signin/?next=' . rawurlencode($base . 'storage/'), true, 303);
    exit;
}
$error  = null;
$notice = null;
$allowed = mb_drive_allowed($pdo, $user);
if (isset($_GET['drive'])) {
    $r = (string) $_GET['drive'];
    if ($r === 'connected') { $notice = mb_drive_message('connected'); } else { $error = mb_drive_message($r); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!mb_csrf_ok((string) ($_POST['csrf'] ?? ''))) {
            throw new MbAccountError('Your session form expired. Please try again.');
        }
        switch ((string) ($_POST['act'] ?? '')) {
            case 'connect':
                try {
                    header('Location: ' . mb_drive_begin($pdo, $user, $base . 'storage/'), true, 303);
                    exit;
                } catch (MbGoogleError $e) {
                    throw new MbAccountError($e->reason === 'toomany' ? mb_google_message('toomany') : mb_drive_message($e->reason));
                }
            case 'check':
                $c = mb_drive_check($pdo, (int) $user['id']);
                $c['ok'] ? $notice = $c['message'] : $error = $c['message'];
                break;
            case 'disconnect':
                $notice = mb_drive_disconnect($pdo, (int) $user['id']) ? 'Google Drive is disconnected. Mashpad can no longer reach your Drive. The Mashpad folder and its files are still in your Drive: they\'re yours.' : 'Google Drive wasn\'t connected.';
                break;
            default:
                throw new MbAccountError('Unknown action.');
        }
    } catch (MbAccountError $x) {
        $error = $x->getMessage();
    }
}
$status = mb_drive_status($pdo, (int) $user['id']);
$csrf   = mb_csrf_token();
$when   = fn (int $t) => gmdate('j M Y, H:i', $t) . ' UTC';
mb_page_start('Storage', '', ['settings' => 'storage', 'current' => 'storage']);
?>
<div class="form-page">
  <h1>Storage</h1>
  <p>Connect your Google Drive and Mashpad makes a folder called <strong>Mashpad</strong> in it. Agents can use a pad's folder only when you turn Google Drive on for that pad.</p>
  <details class="storage-more"><summary>How the permission works</summary>
    <p>Mashpad asks Google for the narrow permission to see and change only the files and folders <em>it</em> creates there: it can't see anything else in your Drive. This is separate from signing in with Google. When you turn Drive on for a pad, Mashpad makes a folder for it inside the Mashpad folder, and you choose what your own agents and invited agents may do there. Every use is recorded for you.</p>
  </details>
<?php if ($notice): ?><p class="notice" role="status"><?= mb_e($notice) ?></p><?php endif; ?>
<?php if ($error): ?><p class="error" role="alert"><?= mb_e($error) ?></p><?php endif; ?>
<?php if (!mb_google_enabled()): ?>
  <p>Google isn't set up on this site yet, so Drive can't be connected.</p>
<?php elseif (!$allowed && !$status): ?>
  <p><strong>Storage is part of the Plus plan.</strong> Your account is on the <?= mb_e((string) ($user['plan_code'] ?? 'free')) ?> plan. See <a href="<?= mb_e($base) ?>pricing/">Pricing</a>.</p>
<?php elseif ($status): ?>
  <h2>Connected</h2>
  <dl class="storage-details">
    <div><dt>Google account</dt><dd><?= mb_e($status['email']) ?></dd></div>
    <div><dt>Folder</dt><dd><?= $status['folder_url'] ? '<a href="' . mb_e($status['folder_url']) . '" rel="noopener noreferrer" target="_blank">Open the Mashpad folder</a>' : 'Not made yet' ?></dd></div>
    <div><dt>Connected</dt><dd><?= mb_e($when($status['created'])) ?></dd></div>
    <?php if ($status['last_ok']): ?><div><dt>Last checked</dt><dd><?= mb_e($when($status['last_ok'])) ?></dd></div><?php endif; ?>
  </dl>
<?php if (!$allowed): ?><p class="hint">Your plan no longer includes storage, so nothing new will be added to it.</p><?php endif; ?>
  <div class="key-actions">
    <form method="post" action="./"><input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="act" value="check"><button type="submit" class="quiet">Check the connection</button></form>
    <form method="post" action="./" data-confirm="Mashpad stops being able to reach your Drive, and the access is revoked at Google. The Mashpad folder and its files stay in your Drive." data-confirm-title="Disconnect Google Drive?" data-confirm-action="Disconnect" data-confirm-danger="yes"><input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="act" value="disconnect"><button type="submit" class="danger">Disconnect Google Drive</button></form>
  </div>
<?php else: ?>
  <form method="post" action="./">
    <input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="act" value="connect">
    <button type="submit">Connect Google Drive</button>
  </form>
  <p class="hint">You'll be sent to Google to approve it. This is separate from signing in with Google. You can disconnect at any time here, or at myaccount.google.com/permissions.</p>
<?php endif; ?>
</div>
<?php mb_page_end();
