<?php
/*
 * Stream status for the main page.
 *
 * Read-only JSON: is the Twitch channel live right now, and when is the next
 * Office Hours stream on the public calendar. Takes no input. Results are
 * cached in logs/stream-status.json so visitors never trigger more than one
 * Twitch check per 45 seconds and one calendar fetch per 5 minutes.
 */

const SS_TWITCH_CHANNEL = 'actualeducation';
const SS_EVENT_MATCH    = 'Office Hours';
const SS_TWITCH_TTL     = 45;    // seconds between Twitch checks
const SS_CALENDAR_TTL   = 300;   // seconds between calendar fetches
const SS_STATE_FILE     = __DIR__ . '/logs/stream-status.json';

$ssState      = array();
$ssHandle     = null;
$ssInCalendar = false;
$ssResponded  = false;

// recess-calendar.php exits on a failed fetch. If that happens mid-include,
// still answer with whatever we have.
register_shutdown_function(function () {
    global $ssInCalendar, $ssResponded;
    if ($ssInCalendar && !$ssResponded) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(200);
        ss_finish();
    }
});

$ssHandle = @fopen(SS_STATE_FILE, 'c+');
$haveLock = false;

if ($ssHandle) {
    // Only one request refreshes at a time; the rest serve the cached copy.
    $haveLock = flock($ssHandle, LOCK_EX | LOCK_NB);
    if (!$haveLock) {
        flock($ssHandle, LOCK_SH);
    }
    $raw = stream_get_contents($ssHandle);
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (is_array($decoded)) {
        $ssState = $decoded;
    }
}

$now = time();

if ($haveLock) {
    if ($now - (int) ($ssState['twitchCheckedAt'] ?? 0) >= SS_TWITCH_TTL) {
        $live = ss_twitch_is_live(SS_TWITCH_CHANNEL);
        $ssState['twitchCheckedAt'] = $now;
        if ($live !== null) {
            $ssState['live'] = $live;
            $ssState['twitchKnownAt'] = $now;
            if ($live) {
                $ssState['lastLiveAt'] = $now;
            }
        }
    }

    if ($now - (int) ($ssState['calendarCheckedAt'] ?? 0) >= SS_CALENDAR_TTL) {
        // Until the fetch succeeds, allow a retry after one minute.
        $ssState['calendarCheckedAt'] = $now - SS_CALENDAR_TTL + 60;
        $event = ss_next_event();
        if ($event !== false) {
            $ssState['calendarCheckedAt'] = $now;
            $previous = $ssState['next'] ?? null;
            // The calendar only reports events that have not started. Keep the
            // one that just started so the page can say "starting soon".
            if (is_array($previous) && (!is_array($event) || $event['start'] !== $previous['start'])
                && $previous['start'] <= $now && $previous['end'] > $now) {
                $ssState['current'] = $previous;
            }
            $ssState['next'] = $event;
            $ssState['calendarKnownAt'] = $now;
        }
    }
}

ss_finish();

function ss_finish()
{
    global $ssState, $ssHandle, $ssResponded, $haveLock;
    $ssResponded = true;
    $now = time();

    if ($ssHandle) {
        if (!empty($haveLock)) {
            ftruncate($ssHandle, 0);
            rewind($ssHandle);
            fwrite($ssHandle, json_encode($ssState));
            fflush($ssHandle);
        }
        flock($ssHandle, LOCK_UN);
        fclose($ssHandle);
        $ssHandle = null;
    }

    // A Twitch answer older than three minutes is not trusted.
    $live = !empty($ssState['live']) && ($now - (int) ($ssState['twitchKnownAt'] ?? 0)) <= 180;

    $next = $ssState['next'] ?? null;
    $current = $ssState['current'] ?? null;

    // Between calendar refreshes the "next" event may already have started.
    if (is_array($next) && $next['start'] <= $now) {
        if ($next['end'] > $now) {
            $current = $next;
        }
        $next = null;
    }
    if (is_array($current) && ($current['start'] > $now || $current['end'] <= $now)) {
        $current = null;
    }
    // Went live during this slot and is offline again: the stream is over.
    if (is_array($current) && !$live && (int) ($ssState['lastLiveAt'] ?? 0) >= $current['start']) {
        $current = null;
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(array(
        'ok'        => true,
        'now'       => $now,
        'live'      => $live,
        'twitchUrl' => 'https://twitch.tv/' . SS_TWITCH_CHANNEL,
        'current'   => $current,
        'next'      => $next,
    ));
}

/*
 * Twitch serves a preview image for a channel only while it is live;
 * otherwise it redirects to a "404" placeholder. No API key involved.
 * Returns true, false, or null when the answer is unclear.
 */
function ss_twitch_is_live($channel)
{
    $url = 'https://static-cdn.jtvnw.net/previews-ttv/live_user_' . rawurlencode(strtolower($channel)) . '-320x180.jpg';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 4);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; stream-status)');
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redirect = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    if ($code === 200) {
        return true;
    }
    if ($code >= 300 && $code < 400 && strpos($redirect, '404_preview') !== false) {
        return false;
    }
    if ($code === 404) {
        return false;
    }
    return null;
}

/*
 * Reuses the calendar reader in recess-calendar.php without changing it.
 * Returns array(start, end), null when nothing is scheduled, false on failure.
 */
function ss_next_event()
{
    global $ssInCalendar;

    $_GET['match'] = SS_EVENT_MATCH;
    $ssInCalendar = true;
    ob_start();
    include __DIR__ . '/recess-calendar.php';
    $out = ob_get_clean();
    $ssInCalendar = false;
    header_remove('Cache-Control');

    $data = json_decode((string) $out, true);
    if (!is_array($data) || empty($data['ok'])) {
        return false;
    }
    if (empty($data['nextEvent']) || !is_array($data['nextEvent'])) {
        return null;
    }

    $start = (int) ($data['nextEvent']['startTimestamp'] ?? 0);
    $end = !empty($data['nextEvent']['endTime']) ? strtotime($data['nextEvent']['endTime']) : false;
    if ($start <= 0) {
        return false;
    }
    if (!$end || $end <= $start) {
        $end = $start + 7200;
    }

    return array('start' => $start, 'end' => (int) $end);
}
