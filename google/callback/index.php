<?php
/** Where Google sends people back to. This address must be listed, exactly, as an authorized redirect URI in the Google client. */
declare(strict_types=1);
require_once __DIR__ . '/../../src/google.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');                       // the code in the address goes nowhere else
$clear = static fn () => setcookie(MB_GOOGLE_COOKIE, '', ['expires' => 1, 'path' => mb_base_path(), 'secure' => mb_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
$to    = static fn (string $reason, string $next = '') => mb_base_path() . 'signin/?google=' . rawurlencode($reason) . ($next !== '' && $next !== mb_base_path() ? '&next=' . rawurlencode($next) : '');
$next  = '';
try {
    $pdo = mb_db();
    if ($pdo === null) {
        throw new MbGoogleError('failed');
    }
    $done = mb_google_complete($pdo, (string) ($_GET['state'] ?? ''), (string) ($_COOKIE[MB_GOOGLE_COOKIE] ?? ''), (string) ($_GET['code'] ?? ''),
        isset($_GET['error']) ? (string) $_GET['error'] : null);
    $next = (string) $done['next'];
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
    if ($e->clearCookie) {
        $clear();
    }
    header('Location: ' . $to($e->reason, $next), true, 303);
} catch (Throwable $t) {
    $clear();
    header('Location: ' . $to('failed', $next), true, 303);
}
