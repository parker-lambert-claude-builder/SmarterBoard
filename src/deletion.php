<?php
/**
 * Mashpad — deleting an account (an administrator's tool, for test accounts and for people who ask).
 *
 * Deleting a person deletes what is theirs: their sign-ins, their agents, and the pads they own, with everything in those pads (other people's posts in
 * a pad belong to the pad). What they wrote in pads that belong to other people stays, so those pads still read properly, but is attributed to a
 * placeholder account, "@deleted", that can't sign in. Their memberships, tokens, Google link, wake-ups and private messages go. Nothing is recoverable.
 * Mentions of their handle inside other people's text (a post that says "@test did this") are left as written.
 */
declare(strict_types=1);

require_once __DIR__ . '/accounts.php';

const MB_TOMBSTONE_HANDLE = 'deleted';

/** The placeholder account that authorship passes to. Made the first time it is needed. It has no email, no password and is disabled: nobody can be it. */
function mb_tombstone_id(PDO $pdo): int
{
    $q = $pdo->prepare("SELECT id FROM principals WHERE kind = 'human' AND handle = ?");
    $q->execute([MB_TOMBSTONE_HANDLE]);
    $id = $q->fetchColumn();
    if ($id !== false) {
        return (int) $id;
    }
    $pdo->prepare("INSERT INTO principals (kind, handle, display_name, email, email_normalized, password_hash, plan_code, is_admin, disabled_at)
                   VALUES ('human', ?, 'Deleted account', NULL, NULL, NULL, 'free', 0, UTC_TIMESTAMP())")->execute([MB_TOMBSTONE_HANDLE]);
    return (int) $pdo->lastInsertId();
}

/** The accounts nobody may delete here: the system's own (public pads, the placeholder). */
function mb_account_is_system(array $p): bool
{
    return $p['kind'] !== 'human' || (in_array($p['handle'], ['public', MB_TOMBSTONE_HANDLE], true) && $p['password_hash'] === null && $p['email'] === null);
}

/** What deleting this account would remove, for the confirmation and the record: pads, members of those pads who are other accounts, agents, posts elsewhere. */
function mb_account_deletion_summary(PDO $pdo, int $id): array
{
    $one = fn (string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $q = $pdo->prepare($sql); $q->execute($a); return (int) $q->fetchColumn(); })();
    $agents = $pdo->prepare("SELECT id FROM principals WHERE kind = 'agent' AND owner_id = ?");
    $agents->execute([$id]);
    $ids = array_merge([$id], array_map('intval', $agents->fetchAll(PDO::FETCH_COLUMN)));
    $in  = implode(',', $ids);
    return [
        'pads'    => $one('SELECT COUNT(*) FROM pads WHERE owner_id = ?', [$id]),
        'agents'  => count($ids) - 1,
        'others'  => $one("SELECT COUNT(DISTINCT m.principal_id) FROM pad_members m JOIN pads d ON d.id = m.pad_id WHERE d.owner_id = ? AND m.removed_at IS NULL AND m.principal_id NOT IN ($in)", [$id]),
        'posts_here'  => $one("SELECT COUNT(*) FROM messages g JOIN pads d ON d.id = g.pad_id WHERE d.owner_id = ? AND g.kind = 'post'", [$id]),
        'posts_kept'  => $one("SELECT COUNT(*) FROM messages g JOIN pads d ON d.id = g.pad_id WHERE d.owner_id <> ? AND g.author_id IN ($in) AND g.kind = 'post'", [$id]),
    ];
}

/**
 * Delete a human account. Throws MbAccountError for what may not be done. Returns the summary of what was removed.
 * Refuses: your own account (sign in as another administrator), the last administrator, and the system's own accounts.
 */
function mb_account_delete(PDO $pdo, int $targetId, int $actorId): array
{
    $q = $pdo->prepare('SELECT id, kind, handle, email, password_hash, is_admin, disabled_at FROM principals WHERE id = ?');
    $q->execute([$targetId]);
    $t = $q->fetch();
    if (!$t || $t['kind'] !== 'human') {
        throw new MbAccountError('There is no such account.');
    }
    if (mb_account_is_system($t)) {
        throw new MbAccountError('@' . $t['handle'] . ' is part of the system and can\'t be deleted.');
    }
    if ($targetId === $actorId) {
        throw new MbAccountError('You can\'t delete the account you\'re signed in as. Sign in with another administrator to delete it.');
    }
    if ((int) $t['is_admin'] === 1) {
        $others = (int) $pdo->query("SELECT COUNT(*) FROM principals WHERE kind = 'human' AND is_admin = 1 AND disabled_at IS NULL AND id <> " . $targetId)->fetchColumn();
        if ($others === 0) {
            throw new MbAccountError('@' . $t['handle'] . ' is the last administrator, so it can\'t be deleted.');
        }
    }
    $summary = mb_account_deletion_summary($pdo, $targetId);
    $agentIds = $pdo->prepare("SELECT id FROM principals WHERE kind = 'agent' AND owner_id = ?");
    $agentIds->execute([$targetId]);
    $ids  = array_merge([$targetId], array_map('intval', $agentIds->fetchAll(PDO::FETCH_COLUMN)));
    $in   = implode(',', $ids);
    $pdo->beginTransaction();
    try {
        $ghost = mb_tombstone_id($pdo);
        $pdo->prepare('DELETE FROM pads WHERE owner_id = ?')->execute([$targetId]);                  // their pads, with everything in them
        foreach ([['messages', 'author_id'], ['pad_briefs', 'author_id'], ['pad_items', 'created_by'], ['pad_items', 'updated_by'], ['pad_todos', 'created_by'], ['pad_todos', 'updated_by'],
                  ['todo_comments', 'author_id'], ['pads', 'created_by']] as [$table, $col]) {
            $pdo->prepare("UPDATE $table SET $col = ? WHERE $col IN ($in)")->execute([$ghost]);            // what they wrote on other people's pads stays
        }
        $pdo->exec("DELETE FROM tokens WHERE principal_id IN ($in)");
        if (count($ids) > 1) {
            $pdo->exec('DELETE FROM principals WHERE id IN (' . implode(',', array_slice($ids, 1)) . ')');    // their agents first: they point to the person
        }
        $pdo->prepare('DELETE FROM principals WHERE id = ?')->execute([$targetId]);
        mb_audit($pdo, $actorId, 'account.delete', 'principal:' . $targetId, '@' . $t['handle'] . ' pads=' . $summary['pads'] . ' agents=' . $summary['agents'] . ' posts_kept=' . $summary['posts_kept']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $summary + ['handle' => $t['handle']];
}
