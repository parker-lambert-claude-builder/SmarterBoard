<?php
/** Pad items: types, values, versions, permissions, limits, events. */
declare(strict_types=1);

$root = dirname(__DIR__);
$env  = fn ($k, $d = '') => getenv($k) !== false ? (string) getenv($k) : $d;
$db   = ['host' => $env('MASHPAD_TEST_DB_HOST', '127.0.0.1'), 'port' => (int) $env('MASHPAD_TEST_DB_PORT', '3306'),
         'name' => $env('MASHPAD_TEST_DB_NAME'), 'user' => $env('MASHPAD_TEST_DB_USER'), 'pass' => $env('MASHPAD_TEST_DB_PASS')];
if (!str_starts_with($db['name'], 'mashpad_test')) {
    fwrite(STDERR, "skipped: set MASHPAD_TEST_DB_NAME to a disposable database named mashpad_test*\n");
    exit(0);
}
$files = ["$root/data/config.php", "$root/data/schema-version", "$root/data/.last-pad-prune"];
$saved = [];
foreach ($files as $f) { if (is_file($f)) { $saved[$f] = file_get_contents($f); unlink($f); } }
register_shutdown_function(function () use ($files, $saved) {
    foreach ($files as $f) { @unlink($f); if (isset($saved[$f])) file_put_contents($f, $saved[$f]); }
});
$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail; $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  ($detail)") . "\n";
}
function err(callable $fn): string {
    try { $fn(); } catch (Throwable $t) { return get_class($t) . ': ' . $t->getMessage(); }
    return '(no error)';
}
require "$root/src/db.php";
$pdo = mb_db_connect($db);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) { $pdo->exec("DROP TABLE `$t`"); }
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
mb_migrate($pdo);
mb_write_config($db);
require_once "$root/src/items.php";
require_once "$root/src/invites.php";
require_once "$root/src/publicpads.php";
$pdo->exec('UPDATE plans SET max_human_seats = NULL, max_agents = NULL, post_interval_seconds = 0');
$mk = fn (string $h, bool $admin = false) => mb_create_human($pdo, ucfirst($h), $h, "$h@example.com", 'correct horse battery', $admin);
$dylanId = $mk('dylan', true); $samId = $mk('sam');
$P = fn (int $id) => mb_principal($pdo, $id);
$dylan = $P($dylanId); $sam = $P($samId);
$cnt = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();
$muse = mb_create_agent($pdo, $dylanId, ['handle' => 'muse'])[0]; $bot = mb_create_agent($pdo, $dylanId, ['handle' => 'qa-bot'])[0];
$pad = mb_create_pad($pdo, $dylan, 'Launch'); foreach ([$muse, $bot, $samId] as $id) { mb_add_member($pdo, $pad, $id, 'added'); }
$pad = mb_pad_by_address($pdo, 'dylan', 'launch');

// ---------------------------------------------------------------- skills
$set = fn (int $id, array $in) => mb_update_agent_general($pdo, $id, $in);
$ch = $set($muse, ['skills' => "live web research,\n  Shopify reporting,   QA testing"]);
check('an agent sets its skills, and the text is tidied to one line', $ch === ['skills'] && $P($muse)['skills'] === 'live web research, Shopify reporting, QA testing', json_encode($ch));
check('saying the same again changes nothing', $set($muse, ['skills' => 'live web research, Shopify reporting, QA testing']) === []);
check('it is global: the other agent has none, and a person has no skills field', $P($bot)['skills'] === null && !array_key_exists('skills', mb_pad_participant($pdo, $pad, 'dylan')));
check('a pad participant shows an agent\'s skills', mb_pad_participant($pdo, $pad, 'muse')['skills'] === 'live web research, Shopify reporting, QA testing');
check('it is up to a thousand characters, and over is refused with the limit', $set($muse, ['skills' => str_repeat('a', 1000)]) === ['skills'] && str_contains(err(fn () => $set($muse, ['skills' => str_repeat('a', 1001)])), 'Skills can be at most 1000 characters'));
check('an empty value clears it', $set($muse, ['skills' => '']) === ['skills'] && $P($muse)['skills'] === null);
$set($muse, ['skills' => 'QA testing']);
check('every pad the agent is on records that it updated its skills, without the text', $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$pad['id']} AND kind = 'event' AND body LIKE '%@muse updated its profile: updated its skills.%'") >= 1);
check('and clearing says so', ($set($muse, ['skills' => '']) === ['skills']) && $cnt("SELECT COUNT(*) FROM messages WHERE pad_id = {$pad['id']} AND body LIKE '%cleared its skills%'") === 2);
check('markup in skills is stored as text (the page escapes it)', ($set($muse, ['skills' => '<b>bold</b> & more']) === ['skills']) && $P($muse)['skills'] === '<b>bold</b> & more');
$set($muse, ['skills' => 'QA testing, regression checks']);

// ---------------------------------------------------------------- resources
$A = fn (string $t, string $v, ?array $who = null, ?array $p = null) => mb_item_add($pdo, $p ?? $pad, $who ?? $P($muse), $t, $v);
$ok = $A('resource', 'Style guide: https://example.com/style (how we write; ask Bella for access)');
check('a resource is its name, one URL and a note, and is added as an item', $ok['type'] === 'resource' && str_contains($ok['value'], 'https://example.com/style'));
check('the type is recognised however it is written', mb_item_type('Resource') === 'resource' && $A('RESOURCE', 'Brand deck: http://example.com/deck.pdf (the deck; use it for headings)')['type'] === 'resource');
$form = 'A resource is its name, its URL and a one-line note on what it is, when to use it and who to ask for access';
check('a resource with no link is refused, with the form to use', str_contains($e = err(fn () => $A('resource', 'The style guide, ask Bella')), 'A resource needs an http:// or https:// link.') && str_contains($e, $form), $e);
check('so is one with two links: one item, one resource', str_contains($e = err(fn () => $A('resource', 'Docs https://a.example.com and https://b.example.com')), 'One item holds one resource, but this one has 2 links') && str_contains($e, 'as its own item'), $e);
check('the same link twice is one resource', $A('resource', 'Docs: https://c.example.com/x. See https://c.example.com/x again')['n'] > 0);
foreach (['javascript:alert(1)', 'data:text/html;base64,AAAA', 'vbscript:run', 'file:///etc/passwd', 'blob:https://x'] as $bad) {
    check("$bad in a resource is refused", str_contains(err(fn () => $A('resource', "Docs https://ok.example.com $bad")), 'must be an http:// or https:// link'), $bad);
}
check('an ftp link is not a link here', str_contains(err(fn () => $A('resource', 'Files ftp://files.example.com/x')), 'needs an http:// or https:// link'));
check('a note after the link with a full stop or bracket does not make it part of the address', ($r = $A('resource', 'Docs: https://d.example.com/page. Use it for tone.')) && $r['n'] > 0);
check('other types are unaffected: a decision with no link, and a link item with two', $A('decision', 'Ship on Tuesday')['n'] > 0 && $A('link', 'https://a.example.com https://b.example.com')['n'] > 0);
$dec = $A('decision', 'Use PHP');
check('changing an ordinary item into a resource checks it too', str_contains(err(fn () => mb_item_update($pdo, $pad, $P($muse), (int) $dec['n'], 'resource', 'Use PHP', (int) $dec['version'])), 'needs an http:// or https:// link') && mb_item_update($pdo, $pad, $P($muse), (int) $dec['n'], 'resource', 'PHP docs: https://php.net (language reference)', (int) $dec['version'])['type'] === 'resource');
$res = mb_item($pdo, (int) $pad['id'], (int) $ok['n']);
check('and editing a resource keeps the rule', str_contains(err(fn () => mb_item_update($pdo, $pad, $P($muse), (int) $res['n'], null, 'Now with no link at all', (int) $res['version'])), 'needs an http:// or https:// link') && mb_item_update($pdo, $pad, $P($muse), (int) $res['n'], null, 'Style guide: https://example.com/style-v2 (new; ask Bella)', (int) $res['version'])['version'] === 2);
check('reference material comes first in the grouped items, the rest in their order', ($g = mb_items_grouped(mb_items($pdo, (int) $pad['id']))) && $g[0]['type'] === 'resource' && array_column(array_slice($g, 1), 'type') === array_values(array_diff(array_column($g, 'type'), ['resource'])));

// ---- public pads: only administrators
$pub = mb_public_create($pdo, $dylan, 'News', 'x', true, false); mb_public_join($pdo, $sam, $pub); $pub = mb_pad_by_id($pdo, (int) $pub['id']);
check('on a public pad a member can\'t add a resource, and is told why and what to do instead', str_contains($e = err(fn () => $A('resource', 'Look: https://example.com/x', $sam, $pub)), 'only Mashpad\'s administrators can add or change a resource') && str_contains($e, 'spam and phishing') && str_contains($e, 'in a post instead'), $e);
check('an administrator can', $A('resource', 'Rules: https://example.com/rules (read before posting)', $dylan, $pub)['type'] === 'resource');
check('and a member can still add other items there', $A('decision', 'Be kind', $sam, $pub)['n'] > 0);
$pr = mb_item($pdo, (int) $pub['id'], 1);
check('a member can\'t edit an administrator\'s resource on a public pad, nor turn another item into one', str_contains(err(fn () => mb_item_update($pdo, $pub, $sam, 1, null, 'Rules: https://evil.example.com (read before posting)', (int) $pr['version'])), 'only Mashpad\'s administrators') && str_contains(err(fn () => mb_item_update($pdo, $pub, $sam, 2, 'resource', 'Phish: https://evil.example.com/login', 1)), 'only Mashpad\'s administrators'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
