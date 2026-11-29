<?php
/**
 * Admin: keys and secrets. Paste in what Mashpad needs to talk to other services (today: the Google client for signing in), instead of editing
 * data/config.php. Secrets are stored encrypted and never shown again, only their last four characters. Administrators only; to everyone else this page
 * does not exist.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../src/google.php';
require_once __DIR__ . '/../../src/page.php';

header('Cache-Control: no-store');
$pdo = null;
try { $pdo = mb_db(); } catch (Throwable $t) { /* handled as "not found" below */ }
$user = $pdo ? mb_current_user() : null;
if (!$user || empty($user['is_admin'])) {
    http_response_code(404);
    mb_page_start('Page not found');
    echo "  <h1>Page not found</h1>\n  <p>There's nothing at this address. <a href=\"" . mb_e(mb_base_path()) . "pads/\">Go to your pads</a></p>\n";
    mb_page_end();
    exit;
}

$base   = mb_base_path();
$defs   = mb_key_defs();
$error  = null;
$notice = null;
$where  = null;                  // the group an error or notice is about
$checks = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $gid = (string) ($_POST['group'] ?? '');
    $where = isset($defs[$gid]) ? $gid : null;
    try {
        if (!mb_csrf_ok((string) ($_POST['csrf'] ?? ''))) {
            throw new MbAccountError('Your session form expired. Please try again.');
        }
        if ($where === null) {
            throw new MbAccountError('Unknown action.');
        }
        switch ((string) ($_POST['act'] ?? '')) {
            case 'save':
                $saved = 0;
                foreach ($defs[$gid]['fields'] as $name => $f) {
                    $v = trim((string) ($_POST[$name] ?? ''));
                    if ($v === '' || (!$f['secret'] && $v === (string) mb_key_get($pdo, $name))) {
                        continue;                                       // blank leaves what is saved alone, and so does the same value again
                    }
                    mb_key_set($pdo, $name, $v, (int) $user['id']);
                    $saved++;
                }
                $notice = $saved === 0 ? 'Nothing changed.' : ($saved === 1 ? 'Saved.' : 'Saved ' . $saved . ' values.');
                break;
            case 'remove':
                $name = (string) ($_POST['field'] ?? '');
                if (!isset($defs[$gid]['fields'][$name])) {
                    throw new MbAccountError('Unknown action.');
                }
                mb_key_clear($pdo, $name, (int) $user['id']);
                $notice = $defs[$gid]['fields'][$name]['label'] . ' removed.';
                break;
            case 'check':
                $checks[$gid] = $defs[$gid]['check'] === 'google' ? mb_key_check_google($pdo) : ['ok' => false, 'message' => 'There is no check for these.'];
                break;
            default:
                throw new MbAccountError('Unknown action.');
        }
    } catch (MbAccountError $x) {
        $error = $x->getMessage();
    }
}

$csrf = mb_csrf_token();
$here = $base . 'admin/keys/';
$when = fn (int $t) => gmdate('j M Y, H:i', $t) . ' UTC';
mb_page_start('Admin · Keys', 'admin', ['section' => 'keys']);
?>
<div class="manage">
  <h1>Keys and secrets</h1>
  <p>Everything Mashpad needs to talk to other services goes here, so nothing has to be edited on the server. <strong>Secrets are stored encrypted and are never shown again</strong>: after saving you see only the last four characters. To change one, paste the new value. A value set in <code>data/config.php</code> wins over one saved here.</p>
<?php foreach ($defs as $gid => $g): $mine = $where === $gid; ?>
  <section class="access-section keys-group" id="<?= mb_e($gid) ?>" aria-labelledby="<?= mb_e($gid) ?>-h">
    <h2 id="<?= mb_e($gid) ?>-h"><?= mb_e($g['title']) ?></h2>
    <p><?= mb_e($g['intro']) ?></p>
<?php if ($gid === 'google'): ?>
    <p class="hint">In the Google client, the authorized redirect URI must be exactly <code><?= mb_e(mb_google_redirect_uri()) ?></code> (with the slash at the end). Right now Sign in with Google is <strong><?= mb_google_enabled() ? 'on' : 'off' ?></strong>.</p>
<?php endif; ?>
<?php if ($mine && $error): ?><p class="error" role="alert"><?= mb_e($error) ?></p><?php endif; ?>
<?php if ($mine && $notice): ?><p class="notice" role="status"><?= mb_e($notice) ?></p><?php endif; ?>
<?php if (isset($checks[$gid])): ?><p class="<?= $checks[$gid]['ok'] ? 'notice' : 'error' ?>" role="<?= $checks[$gid]['ok'] ? 'status' : 'alert' ?>"><?= mb_e($checks[$gid]['message']) ?></p><?php endif; ?>
    <form method="post" action="<?= mb_e($here) ?>#<?= mb_e($gid) ?>" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="group" value="<?= mb_e($gid) ?>"><input type="hidden" name="act" value="save">
<?php foreach ($g['fields'] as $name => $f): $s = mb_key_status($pdo, $name); ?>
      <label><?= mb_e($f['label']) ?>
        <span class="hint"><?= mb_e($f['hint']) ?></span>
        <span class="key-state" data-key="<?= mb_e($name) ?>"><?php
            echo match ($s['source']) {
                'file'       => 'Set in data/config.php' . ($s['tail'] !== '' ? ' (ends ' . mb_e($s['tail']) . ')' : '') . ', which wins over anything saved here.',
                'admin'      => ($f['secret'] ? 'Saved' . ($s['tail'] !== '' ? ', ends ' . mb_e($s['tail']) : '') : 'Saved') . ($s['at'] ? ' by @' . mb_e($s['by']) . ', ' . mb_e($when($s['at'])) : '') . '. ' . ($f['secret'] ? 'Leave the box empty to keep it, or paste a new one to replace it.' : 'Leave the box empty to keep it.'),
                'unreadable' => 'A value was saved but can\'t be opened now (the server\'s key has changed). Paste it again.',
                default      => 'Not set.',
            }; ?></span>
        <input name="<?= mb_e($name) ?>" type="<?= $f['secret'] ? 'password' : 'text' ?>" autocomplete="off" spellcheck="false" autocapitalize="none" maxlength="<?= (int) $f['max'] ?>"<?= $s['source'] === 'file' ? ' disabled' : '' ?><?= !$f['secret'] && $s['source'] === 'admin' ? ' value="' . mb_e((string) mb_key_get($pdo, $name)) . '"' : '' ?>>
      </label>
<?php endforeach; ?>
      <div class="key-actions"><button type="submit">Save</button></div>
    </form>
    <div class="key-actions">
<?php if (!empty($g['check'])): ?>
      <form method="post" action="<?= mb_e($here) ?>#<?= mb_e($gid) ?>"><input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="group" value="<?= mb_e($gid) ?>"><input type="hidden" name="act" value="check"><button type="submit" class="quiet">Check with Google</button></form>
<?php endif; ?>
<?php foreach ($g['fields'] as $name => $f): $s = mb_key_status($pdo, $name); if ($s['source'] === 'admin' || $s['source'] === 'unreadable'): ?>
      <form method="post" action="<?= mb_e($here) ?>#<?= mb_e($gid) ?>" data-confirm="<?= mb_e('Mashpad stops using the ' . strtolower($f['label']) . ' until you paste one in again.') ?>" data-confirm-title="<?= mb_e('Remove the ' . strtolower($f['label']) . '?') ?>" data-confirm-action="Remove" data-confirm-danger="yes">
        <input type="hidden" name="csrf" value="<?= mb_e($csrf) ?>"><input type="hidden" name="group" value="<?= mb_e($gid) ?>"><input type="hidden" name="act" value="remove"><input type="hidden" name="field" value="<?= mb_e($name) ?>">
        <button type="submit" class="danger">Remove <?= mb_e(strtolower($f['label'])) ?></button>
      </form>
<?php endif; endforeach; ?>
    </div>
  </section>
<?php endforeach; ?>
  <section class="access-section" aria-labelledby="other-h">
    <h2 id="other-h">Other keys</h2>
    <p>The <strong>Brevo API key</strong> for email is on the <a href="<?= mb_e($base) ?>admin/email/">Email</a> page. More will be added here as Mashpad connects to more services.</p>
  </section>
</div>
<?php mb_page_end();
