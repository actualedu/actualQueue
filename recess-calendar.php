<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$calendarId = 'e2d08d872cd71b9eb1379eb38dfc7367505fd3daad1f99a9d7964c990a6e726c@group.calendar.google.com';
$eventMatch = isset($_GET['match']) ? trim((string) $_GET['match']) : '[Actual Gaming]';
$calendarUrl = 'https://calendar.google.com/calendar/ical/' . rawurlencode($calendarId) . '/public/basic.ics';

$ics = fetchCalendarFeed($calendarUrl);
if ($ics === false) {
    http_response_code(502);
    echo json_encode(array(
        'ok' => false,
        'error' => 'calendar_fetch_failed',
    ));
    exit;
}

$events = parseIcsEvents($ics);
$nextEvent = findNextMatchingEvent($events, $eventMatch);

echo json_encode(array(
    'ok' => true,
    'match' => $eventMatch,
    'nextEvent' => $nextEvent,
));

function fetchCalendarFeed($url)
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_USERAGENT, 'ActualOfficeHours Recess Countdown');
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($body) || $body === '' || $code >= 400) {
        return false;
    }

    return $body;
}

function parseIcsEvents($ics)
{
    $lines = preg_split("/\r\n|\n|\r/", $ics);
    $unfolded = array();

    foreach ($lines as $line) {
        if ($line === '') {
            $unfolded[] = '';
            continue;
        }

        $first = substr($line, 0, 1);
        if (($first === ' ' || $first === "\t") && !empty($unfolded)) {
            $unfolded[count($unfolded) - 1] .= substr($line, 1);
        } else {
            $unfolded[] = $line;
        }
    }

    $events = array();
    $current = null;

    foreach ($unfolded as $line) {
        if ($line === 'BEGIN:VEVENT') {
            $current = array(
                'summary' => '',
                'uid' => '',
                'start' => null,
                'end' => null,
                'rrule' => null,
                'exdates' => array(),
                'recurrence_id' => null,
            );
            continue;
        }

        if ($line === 'END:VEVENT') {
            if ($current !== null && $current['start'] instanceof DateTime) {
                $events[] = $current;
            }
            $current = null;
            continue;
        }

        if ($current === null) {
            continue;
        }

        $parsed = parseIcsProperty($line);
        if ($parsed === null) {
            continue;
        }

        $name = $parsed['name'];
        $params = $parsed['params'];
        $value = $parsed['value'];

        if ($name === 'SUMMARY') {
            $current['summary'] = decodeIcsText($value);
        } elseif ($name === 'UID') {
            $current['uid'] = $value;
        } elseif ($name === 'DTSTART') {
            $current['start'] = parseIcsDateValue($value, $params);
        } elseif ($name === 'DTEND') {
            $current['end'] = parseIcsDateValue($value, $params);
        } elseif ($name === 'RRULE') {
            $current['rrule'] = parseRRule($value);
        } elseif ($name === 'EXDATE') {
            $dates = explode(',', $value);
            foreach ($dates as $dateValue) {
                $date = parseIcsDateValue($dateValue, $params);
                if ($date instanceof DateTime) {
                    $current['exdates'][] = $date->format('c');
                }
            }
        } elseif ($name === 'RECURRENCE-ID') {
            $current['recurrence_id'] = parseIcsDateValue($value, $params);
        }
    }

    return $events;
}

function parseIcsProperty($line)
{
    $pos = strpos($line, ':');
    if ($pos === false) {
        return null;
    }

    $left = substr($line, 0, $pos);
    $value = substr($line, $pos + 1);
    $parts = explode(';', $left);
    $name = strtoupper(array_shift($parts));
    $params = array();

    foreach ($parts as $part) {
        $eqPos = strpos($part, '=');
        if ($eqPos === false) {
            continue;
        }
        $paramName = strtoupper(substr($part, 0, $eqPos));
        $paramValue = substr($part, $eqPos + 1);
        $params[$paramName] = $paramValue;
    }

    return array(
        'name' => $name,
        'params' => $params,
        'value' => $value,
    );
}

function parseIcsDateValue($value, array $params)
{
    $timezone = isset($params['TZID']) ? $params['TZID'] : 'UTC';

    if (preg_match('/^\d{8}$/', $value)) {
        return DateTime::createFromFormat('Ymd', $value, new DateTimeZone($timezone));
    }

    if (substr($value, -1) === 'Z') {
        return DateTime::createFromFormat('Ymd\THis\Z', $value, new DateTimeZone('UTC'));
    }

    return DateTime::createFromFormat('Ymd\THis', $value, new DateTimeZone($timezone));
}

function parseRRule($value)
{
    $rule = array();
    $pairs = explode(';', $value);

    foreach ($pairs as $pair) {
        $eqPos = strpos($pair, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = strtoupper(substr($pair, 0, $eqPos));
        $rule[$key] = substr($pair, $eqPos + 1);
    }

    return $rule;
}

function findNextMatchingEvent(array $events, $match)
{
    $now = new DateTime('now', new DateTimeZone('UTC'));
    $overrideKeys = array();
    $candidates = array();

    foreach ($events as $event) {
        if (!empty($event['recurrence_id']) && !empty($event['uid'])) {
            $overrideKeys[$event['uid'] . '|' . $event['recurrence_id']->format('c')] = true;
        }
    }

    foreach ($events as $event) {
        if (!summaryMatches($event['summary'], $match)) {
            continue;
        }

        if (!empty($event['recurrence_id'])) {
            if ($event['start'] > $now) {
                $candidates[] = formatEventForJson($event['summary'], $event['start'], $event['end']);
            }
            continue;
        }

        if (!empty($event['rrule'])) {
            $occurrence = findNextRecurringOccurrence($event, $now, $overrideKeys);
            if ($occurrence !== null) {
                $candidates[] = formatEventForJson($event['summary'], $occurrence['start'], $occurrence['end']);
            }
            continue;
        }

        if ($event['start'] > $now) {
            $candidates[] = formatEventForJson($event['summary'], $event['start'], $event['end']);
        }
    }

    if (empty($candidates)) {
        return null;
    }

    usort($candidates, 'compareEventStart');
    return $candidates[0];
}

function summaryMatches($summary, $match)
{
    return stripos($summary, $match) !== false;
}

function findNextRecurringOccurrence(array $event, DateTime $now, array $overrideKeys)
{
    $rule = $event['rrule'];
    $freq = isset($rule['FREQ']) ? strtoupper($rule['FREQ']) : '';
    if ($freq !== 'WEEKLY' && $freq !== 'DAILY') {
        return null;
    }

    $interval = isset($rule['INTERVAL']) ? max(1, (int) $rule['INTERVAL']) : 1;
    $countLimit = isset($rule['COUNT']) ? (int) $rule['COUNT'] : null;
    $until = null;
    if (isset($rule['UNTIL'])) {
        $until = parseIcsDateValue($rule['UNTIL'], array());
    }

    $start = clone $event['start'];
    $end = $event['end'] instanceof DateTime ? clone $event['end'] : null;
    $duration = $end instanceof DateTime ? ($end->getTimestamp() - $start->getTimestamp()) : 0;
    $byDays = isset($rule['BYDAY']) ? explode(',', strtoupper($rule['BYDAY'])) : array(weekdayCode($start));
    $exdates = array_fill_keys($event['exdates'], true);
    $occurrenceCount = 0;

    $cursor = clone $start;
    $horizon = clone $now;
    $horizon->modify('+365 days');

    while ($cursor <= $horizon) {
        if (matchesFrequency($cursor, $start, $freq, $interval, $byDays)) {
            $occurrenceCount++;
            if ($countLimit !== null && $occurrenceCount > $countLimit) {
                return null;
            }

            if ($until instanceof DateTime && $cursor > $until) {
                return null;
            }

            $key = !empty($event['uid']) ? $event['uid'] . '|' . $cursor->format('c') : null;
            $isExcluded = isset($exdates[$cursor->format('c')]);
            $isOverridden = $key !== null && isset($overrideKeys[$key]);

            if (!$isExcluded && !$isOverridden && $cursor > $now) {
                $nextEnd = clone $cursor;
                if ($duration > 0) {
                    $nextEnd->modify('+' . $duration . ' seconds');
                }
                return array(
                    'start' => clone $cursor,
                    'end' => $nextEnd,
                );
            }
        }

        $cursor->modify('+1 day');
        setTimeFromDate($cursor, $start);
    }

    return null;
}

function matchesFrequency(DateTime $candidate, DateTime $seriesStart, $freq, $interval, array $byDays)
{
    if ($candidate < $seriesStart) {
        return false;
    }

    if ($freq === 'DAILY') {
        $days = floor(($candidate->getTimestamp() - $seriesStart->getTimestamp()) / 86400);
        return $days >= 0 && ($days % $interval) === 0;
    }

    $dayCode = weekdayCode($candidate);
    if (!in_array($dayCode, $byDays, true)) {
        return false;
    }

    $startDay = clone $seriesStart;
    $candidateDay = clone $candidate;
    $startDay->setTime(0, 0, 0);
    $candidateDay->setTime(0, 0, 0);
    $days = floor(($candidateDay->getTimestamp() - $startDay->getTimestamp()) / 86400);
    $weeks = floor($days / 7);

    return $weeks >= 0 && ($weeks % $interval) === 0;
}

function weekdayCode(DateTime $date)
{
    $map = array('SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA');
    return $map[(int) $date->format('w')];
}

function setTimeFromDate(DateTime $target, DateTime $source)
{
    $target->setTime(
        (int) $source->format('H'),
        (int) $source->format('i'),
        (int) $source->format('s')
    );
}

function formatEventForJson($title, DateTime $start, $end)
{
    return array(
        'title' => $title,
        'displayTitle' => formatDisplayTitle($title),
        'startTime' => $start->format('c'),
        'endTime' => $end instanceof DateTime ? $end->format('c') : null,
        'startTimestamp' => $start->getTimestamp(),
    );
}

function compareEventStart(array $a, array $b)
{
    if ($a['startTimestamp'] === $b['startTimestamp']) {
        return 0;
    }

    return ($a['startTimestamp'] < $b['startTimestamp']) ? -1 : 1;
}

function decodeIcsText($value)
{
    return str_replace(
        array('\n', '\N', '\,', '\;', '\\\\'),
        array("\n", "\n", ',', ';', '\\'),
        $value
    );
}

function formatDisplayTitle($title)
{
    $display = preg_replace('/^\s*\[Actual Gaming\]\s*/i', '', $title);
    $display = trim((string) $display);
    return $display !== '' ? $display : trim((string) $title);
}
