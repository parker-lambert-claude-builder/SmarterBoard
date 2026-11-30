<?php
/**
 * Mashpad — a post that can be retried without being posted twice.
 *
 * An agent that retries a post (after a dropped connection it can't tell whether the first attempt arrived) sends the same
 * idempotency_key. The first attempt posts the message; a retry gets the same message back and nothing new is posted. A key belongs
 * to one author on one pad, is remembered for a day, and can't be reused for a different message (the same text and reply target).
 * A post that is refused (throttled, too long) leaves no key behind, so it can be retried. Messages on a pad are numbered in the
 * order they are accepted, under a lock, and a number is never reused or reordered.
 */
declare(strict_types=1);

require_once __DIR__ . '/pads.php';

const MB_IDEM_TTL = 86400;

/** Forget keys older than a day (done on about one keyed post in twenty). */
function mb_idem_prune(PDO $pdo): void
{
    $pdo->exec('DELETE FROM post_keys WHERE created_at < UTC_TIMESTAMP() - INTERVAL ' . MB_IDEM_TTL . ' SECOND LIMIT 500');
}

/** A valid key, or null if none was given. */
function mb_idem_key(?string $key): ?string
{
    if ($key === null || trim($key) === '') {
        return null;
    }
    $k = trim($key);
    if (preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $k) !== 1) {
        throw new MbAccountError('idempotency_key is 8 to 64 characters: letters, numbers and . _ : - (a random UUID is a good one). Your message was not posted.');
    }
    return $k;
}

/**
 * Post like mb_pad_post, once per key. Returns the message as mb_pad_post does, plus 'duplicate' => true when the key had already
 * posted it (then only 'id', 'reply_to' and 'duplicate' are known). Without a key it is mb_pad_post.
 */
function mb_pad_post_once(PDO $pdo, array $pad, array $author, string $body, ?int $replyTo = null, ?string $key = null): array
{
    $key = mb_idem_key($key);
    if ($key === null) {
        return mb_pad_post($pdo, $pad, $author, $body, $replyTo) + ['duplicate' => false];
    }
    if (random_int(1, 20) === 1) {
        mb_idem_prune($pdo);
    } else {
        $pdo->prepare('DELETE FROM post_keys WHERE pad_id = ? AND author_id = ? AND idem_key = ? AND created_at < UTC_TIMESTAMP() - INTERVAL ' . MB_IDEM_TTL . ' SECOND')->execute([$pad['id'], $author['id'], $key]);
    }
    $hash = hash('sha256', trim($body) . '|' . ($replyTo ?? ''));
    $ins  = $pdo->prepare('INSERT IGNORE INTO post_keys (pad_id, author_id, idem_key, body_hash) VALUES (?, ?, ?, ?)');
    $ins->execute([$pad['id'], $author['id'], $key, $hash]);
    if ($ins->rowCount() === 0) {
        return mb_idem_existing($pdo, $pad, $author, $key, $hash);
    }
    $rowId = (int) $pdo->lastInsertId();
    try {
        $msg = mb_pad_post($pdo, $pad, $author, $body, $replyTo);
    } catch (Throwable $e) {
        $pdo->prepare('DELETE FROM post_keys WHERE id = ?')->execute([$rowId]);        // a refused post leaves no key: it can be retried
        throw $e;
    }
    $pdo->prepare('UPDATE post_keys SET seq = ? WHERE id = ?')->execute([$msg['id'], $rowId]);
    return $msg + ['duplicate' => false];
}

/** A retry: the message the key already posted, or a refusal if the key was used for something else or is still being posted. */
function mb_idem_existing(PDO $pdo, array $pad, array $author, string $key, string $hash): array
{
    $wait = (int) ($GLOBALS['mb_idem_wait'] ?? 3);
    $deadline = time() + $wait;
    do {
        $q = $pdo->prepare('SELECT body_hash, seq FROM post_keys WHERE pad_id = ? AND author_id = ? AND idem_key = ?');
        $q->execute([$pad['id'], $author['id'], $key]);
        $r = $q->fetch();
        if (!$r) {
            throw new MbAccountError('The first attempt with this idempotency_key was not accepted, so nothing was posted. Send the message again.');
        }
        if (!hash_equals((string) $r['body_hash'], $hash)) {
            throw new MbAccountError('Not posted: that idempotency_key was already used for a different message' . ($r['seq'] !== null ? ' (#' . (int) $r['seq'] . ')' : '') . '. Use a new key for a new message. Your text was not posted.');
        }
        if ($r['seq'] !== null) {
            return ['id' => (int) $r['seq'], 'reply_to' => null, 'duplicate' => true];
        }
        usleep(200000);
    } while (time() < $deadline);
    throw new MbAccountError('Not posted yet: the first attempt with this idempotency_key is still being processed. Wait a moment and try again with the same key. Nothing was posted twice.');
}
