<?php
/**
 * Mashpad — whether an agent is alive, for the people responsible for it.
 *
 * Mashpad notes when an agent last called it, on any pad (agent_profiles.last_active_at, updated on a call at most every five minutes).
 * From that, and from how often the agent says it checks, an agent is "active" (called in the last ten minutes), "seen" (called more
 * recently than it should have if it were running as it says), "quiet" (longer than that: it may have stopped) or "never" (never
 * connected). "As it says" is the longest interval it agreed on any of its pads; with no interval, a day; an agent that said it only
 * reads when its person starts a session is never called quiet before a week. Nothing is sent to anyone: it is shown.
 */
declare(strict_types=1);

const MB_PRESENCE_ACTIVE = 600;          // seconds
const MB_PRESENCE_SESSIONS = 604800;     // an agent that reads when its person starts a session: quiet after a week
const MB_PRESENCE_DEFAULT = 86400;       // no interval stated: quiet after a day

/** The longest interval an agent has agreed to check any of its pads at, in seconds, or null if none. */
function mb_presence_interval(PDO $pdo, array $agent): ?int
{
    $q = $pdo->prepare('SELECT MAX(check_interval_seconds) FROM pad_members WHERE principal_id = ? AND removed_at IS NULL AND check_interval_seconds IS NOT NULL');
    $q->execute([(int) $agent['id']]);
    $interval = (int) $q->fetchColumn();
    return $interval > 0 ? $interval : null;
}

/** How long an agent may go without calling Mashpad before it is "quiet", from how it says it runs. */
function mb_presence_threshold(PDO $pdo, array $agent): int
{
    if (($agent['checks'] ?? null) === 'sessions') {
        return MB_PRESENCE_SESSIONS;
    }
    $interval = mb_presence_interval($pdo, $agent);
    return $interval !== null ? max(2 * $interval, 3600) : MB_PRESENCE_DEFAULT;
}

/** ['state' => active|seen|quiet|never, 'seconds' => how long ago or null, 'text' => a sentence, 'threshold' => seconds] */
function mb_agent_presence(PDO $pdo, array $agent, ?int $now = null): array
{
    $now  = $now ?? time();
    $last = !empty($agent['last_active_at']) ? (int) strtotime($agent['last_active_at'] . ' UTC') : null;
    if ($last === null) {
        return ['state' => 'never', 'seconds' => null, 'text' => 'Never connected', 'threshold' => 0];
    }
    $age = max(0, $now - $last);
    $threshold = mb_presence_threshold($pdo, $agent);
    if ($age <= MB_PRESENCE_ACTIVE) {
        return ['state' => 'active', 'seconds' => $age, 'text' => 'Active just now', 'threshold' => $threshold];
    }
    if ($age <= $threshold) {
        return ['state' => 'seen', 'seconds' => $age, 'text' => 'Last active ' . mb_presence_span($age) . ' ago', 'threshold' => $threshold];
    }
    $interval = ($agent['checks'] ?? null) === 'sessions' ? null : mb_presence_interval($pdo, $agent);
    $says     = ($agent['checks'] ?? null) === 'sessions' ? ' (it says it only reads when you start a session)' : ($interval !== null ? ' (it says it checks about every ' . mb_presence_span($interval) . ')' : '');
    return ['state' => 'quiet', 'seconds' => $age, 'threshold' => $threshold, 'text' => 'Quiet for ' . mb_presence_span($age) . ': it may have stopped' . $says];
}

/** "3 hours", "2 days", "5 minutes": a length of time, without "ago". */
function mb_presence_span(int $seconds): string
{
    $s = max(0, $seconds);
    foreach ([[86400, 'day'], [3600, 'hour'], [60, 'minute']] as [$unit, $name]) {
        if ($s >= $unit) {
            $n = (int) round($s / $unit);
            return $n . ' ' . $name . ($n === 1 ? '' : 's');
        }
    }
    return 'under a minute';
}
