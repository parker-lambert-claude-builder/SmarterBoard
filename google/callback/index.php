<?php
/** Where Google sends people back to. This address must be listed, exactly, as an authorized redirect URI in the Google client. */
declare(strict_types=1);
require_once __DIR__ . '/../../src/google.php';
require_once __DIR__ . '/../../src/drive.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');                       // the code in the address goes nowhere else
$clear = static fn () => setcookie(MB_GOOGLE_COOKIE, '', ['expires' => 1, 'path' => mb_base_path(), 'secure' => mb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
$to    = static fn (string $reason, string $next = '') => mb_base_path() . 'signin/?google=' . rawurlencode($reason) . ($next !== '' && $next !== mb_base_path() ? '&next=' . rawurlencode($next) : '');
$next  = '';
$isDrive = false;
try {
    $pdo = mb_db();
    if ($pdo === null) {
        throw new MbGoogleError('failed');
    }
    $peek = $pdo->prepare("SELECT kind FROM google_auth WHERE token = ?");        // a return for a Drive connection goes back to Storage, not to sign-in
    $peek->execute([substr((string) ($_GET['state'] ?? ''), 0, 64)]);
    $isDrive = $peek->fetchColumn() === 'drive';
    $done = mb_google_complete($pdo, (string) ($_GET['state'] ?? ''), (string) ($_COOKIE[MB_GOOGLE_COOKIE] ?? ''), (string) ($_GET['code'] ?? ''),
        isset($_GET['error']) ? (string) $_GET['error'] : null);
    $next = (string) $done['next'];
    if ($done['kind'] === 'drive') {                                // connecting Drive: no sign-in, no session; the person is already signed in
        $person = mb_current_user();
        $clear();
        if (!$person) {
            throw new MbGoogleError('wrong');
        }
        $back = mb_base_path() . 'storage/';
        try {
            mb_drive_connect($pdo, $person, $done);
            header('Location: ' . $back . '?drive=connected', true, 303);
        } catch (MbGoogleError $e) {
            error_log('Mashpad Drive connection: ' . $e->reason . ' (' . $e->getMessage() . ')');            // no secrets in these details: what the operator needs to find out why
            header('Location: ' . $back . '?drive=' . rawurlencode($e->reason), true, 303);
        }
        exit;
    }
    $r    = mb_google_resolve($pdo, $done['claims']);
    if ($r['status'] === 'new') {
        mb_set_cookie(MB_GOOGLE_COOKIE, mb_google_pending_create($pdo, $done['claims'], $next), time() + MB_GOOGLE_PENDING_TTL);
        header('Location: ' . mb_base_path() . 'google/finish/', true, 303);
        exit;
    }
    mb_create_session($pdo, (int) $r['principal_id']);
    $clear();
    header('Location: ' . ($next !== '' ? $next : mb_base_path() . 'pads/'), true, 303);
} catch (MbGoogleError $e) {
    if (!in_array($e->reason, ['denied', 'expired'], true)) {
        error_log('Mashpad Google: ' . $e->reason . ' (' . $e->getMessage() . ')');
    }
    if ($e->clearCookie) {
        $clear();
    }
    header('Location: ' . ($isDrive && $e->reason !== 'wrong' ? mb_base_path() . 'storage/?drive=' . rawurlencode($e->reason) : $to($e->reason, $next)), true, 303);
} catch (Throwable $t) {
    $clear();
    header('Location: ' . $to('failed', $next), true, 303);
}
