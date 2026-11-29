<?php
/** Start "Sign in with Google": remember the request and send the browser to Google. */
declare(strict_types=1);
require_once __DIR__ . '/../src/google.php';

header('Cache-Control: no-store');
$next = mb_safe_next((string) ($_GET['next'] ?? ''));
$to   = static fn (string $reason) => mb_base_path() . 'signin/?google=' . rawurlencode($reason) . ($next !== mb_base_path() && $next !== '' ? '&next=' . rawurlencode($next) : '');
if (mb_current_user()) {
    header('Location: ' . ($next !== '' ? $next : mb_base_path()), true, 303);
    exit;
}
try {
    $pdo = mb_db();
    if ($pdo === null) {
        throw new MbGoogleError('failed');
    }
    header('Location: ' . mb_google_begin($pdo, $next), true, 302);
} catch (MbGoogleError $e) {
    header('Location: ' . $to($e->reason), true, 303);
} catch (Throwable $t) {
    header('Location: ' . $to('failed'), true, 303);
}
