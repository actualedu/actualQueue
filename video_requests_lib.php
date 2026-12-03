<?php
// ===================================================================
// video_requests_lib.php
// Storage helpers for student video requests. Defines functions only;
// produces no output when requested directly.
//
// Used by:
//   request-video.php   students ask for a short on a topic
//   video-requests.php  admin view of the most requested topics
//
// Data lives in logs/video_requests.json (file-based, like the queue):
//   salt    random value used to hash requester IPs (made on first use)
//   topics  key => { label, count, first, last, voters[], subjects{}, variants{} }
//   rate    requester hash => recent request timestamps (last hour)
// ===================================================================

define('VR_FILE', __DIR__ . '/logs/video_requests.json');
define('VR_TOPIC_MIN', 3);
define('VR_TOPIC_MAX', 80);
define('VR_MAX_TOPICS', 2000);          // distinct topics kept
define('VR_MAX_VOTERS', 5000);          // requester hashes kept per topic
define('VR_MAX_VARIANTS', 6);           // different wordings kept per topic
define('VR_RATE_WINDOW', 3600);         // seconds
define('VR_RATE_MAX', 8);               // requests per requester per window
define('VR_RATE_MIN_GAP', 4);           // seconds between requests

function vr_subjects() {
  return array('Algebra', 'Geometry', 'Precalculus', 'Trigonometry', 'Calculus',
               'Statistics', 'Physics', 'Chemistry', 'Biology', 'SAT / ACT', 'Other');
}

function vr_lower($s) {
  return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

function vr_length($s) {
  return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

// Trim, drop control characters, collapse whitespace.
function vr_clean_text($s) {
  $s = (string)$s;
  if (function_exists('mb_check_encoding') && !mb_check_encoding($s, 'UTF-8')) return '';
  $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
  if ($s === null) return '';
  $s = preg_replace('/\s+/u', ' ', $s);
  if ($s === null) return '';
  return trim($s);
}

// One key per topic, so "the chain rule", "Chain Rule video please" and
// "chain rules" all count toward the same request.
function vr_key($topic) {
  static $filler = null;
  if ($filler === null) {
    $filler = array_flip(array(
      'a', 'an', 'the', 'of', 'on', 'for', 'in', 'to', 'with', 'and', 'or', 'at', 'by', 'from',
      'how', 'do', 'does', 'i', 'you', 'we', 'me', 'my', 'is', 'are', 'can', 'what', 'about',
      'video', 'short', 'please', 'pls', 'plz', 'help', 'need', 'want', 'make', 'more',
      'explain', 'explanation', 'tutorial', 'lesson', 'guide', 'understand',
      'solve', 'solving', 'find', 'finding', 'use', 'using', 'problem', 'question'
    ));
  }

  $s = vr_lower($topic);
  $s = str_replace(array("'", "\xE2\x80\x99"), '', $s);
  $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
  if ($s === null) $s = '';
  $words = preg_split('/ +/', trim($s), -1, PREG_SPLIT_NO_EMPTY);

  $kept = array();
  foreach ($words as $w) {
    // light plural trim: "derivatives" -> "derivative", but keep "calculus", "class"
    if (strlen($w) > 3 && substr($w, -1) === 's' && !preg_match('/(ss|us|is)$/', $w)) {
      $w = substr($w, 0, -1);
    }
    if (isset($filler[$w])) continue;
    $kept[$w] = true;
  }

  $kept = array_keys($kept);
  if (!$kept) $kept = $words;       // topic was all filler words; keep it as typed
  sort($kept, SORT_STRING);
  return substr(implode(' ', $kept), 0, 200);
}

function vr_empty_store() {
  return array('salt' => '', 'topics' => array(), 'rate' => array());
}

function vr_decode_store($raw) {
  $store = vr_empty_store();
  $data = ($raw !== '' && $raw !== false) ? json_decode($raw, true) : null;
  if (is_array($data)) {
    if (isset($data['salt']) && is_string($data['salt'])) $store['salt'] = $data['salt'];
    if (isset($data['topics']) && is_array($data['topics'])) $store['topics'] = $data['topics'];
    if (isset($data['rate']) && is_array($data['rate'])) $store['rate'] = $data['rate'];
  }
  return $store;
}

// Read-only snapshot.
function vr_read_store() {
  if (!is_file(VR_FILE)) return vr_empty_store();
  $fh = @fopen(VR_FILE, 'r');
  if (!$fh) return vr_empty_store();
  flock($fh, LOCK_SH);
  $raw = stream_get_contents($fh);
  flock($fh, LOCK_UN);
  fclose($fh);
  return vr_decode_store($raw);
}

// Run $fn($store) under an exclusive lock. $fn takes the store by reference
// and returns its result; the store is written back when $fn sets $dirty.
function vr_update_store($fn) {
  $fh = @fopen(VR_FILE, 'c+');
  if (!$fh) return array('ok' => false, 'error' => 'storage');
  if (!flock($fh, LOCK_EX)) { fclose($fh); return array('ok' => false, 'error' => 'storage'); }

  $store = vr_decode_store(stream_get_contents($fh));
  $dirty = false;
  $result = $fn($store, $dirty);

  if ($dirty) {
    // Force objects (not lists) so empty maps round-trip as {}
    $out = array(
      'salt'   => $store['salt'],
      'topics' => (object)$store['topics'],
      'rate'   => (object)$store['rate'],
    );
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false) {
      ftruncate($fh, 0);
      rewind($fh);
      fwrite($fh, $json);
      fflush($fh);
    } else {
      $result = array('ok' => false, 'error' => 'storage');
    }
  }

  flock($fh, LOCK_UN);
  fclose($fh);
  return $result;
}

// Record one request. Returns array('ok' => bool, ...).
function vr_add_request($topic, $subject, $ip, $now) {
  return vr_update_store(function (&$store, &$dirty) use ($topic, $subject, $ip, $now) {
    if ($store['salt'] === '') {
      $store['salt'] = bin2hex(random_bytes(16));
      $dirty = true;
    }
    $voter = substr(hash('sha256', $store['salt'] . '|' . $ip), 0, 16);

    // ---- rate limit, and forget anything older than the window ----
    $cutoff = $now - VR_RATE_WINDOW;
    foreach ($store['rate'] as $who => $stamps) {
      $fresh = array();
      if (is_array($stamps)) {
        foreach ($stamps as $ts) { if ((int)$ts > $cutoff) $fresh[] = (int)$ts; }
      }
      if ($fresh) { $store['rate'][$who] = $fresh; } else { unset($store['rate'][$who]); }
    }
    $mine = isset($store['rate'][$voter]) ? $store['rate'][$voter] : array();
    if (count($mine) >= VR_RATE_MAX) {
      return array('ok' => false, 'error' => 'rate');
    }
    if ($mine && ($now - max($mine)) < VR_RATE_MIN_GAP) {
      return array('ok' => false, 'error' => 'rate');
    }

    $key = vr_key($topic);
    if ($key === '') return array('ok' => false, 'error' => 'topic');

    if (!isset($store['topics'][$key])) {
      if (count($store['topics']) >= VR_MAX_TOPICS) {
        return array('ok' => false, 'error' => 'full');
      }
      $store['topics'][$key] = array(
        'label' => $topic, 'count' => 0, 'first' => $now, 'last' => $now,
        'voters' => array(), 'subjects' => array(), 'variants' => array(),
      );
    }
    $t = $store['topics'][$key];
    if (!isset($t['voters']) || !is_array($t['voters'])) $t['voters'] = array();
    if (!isset($t['subjects']) || !is_array($t['subjects'])) $t['subjects'] = array();
    if (!isset($t['variants']) || !is_array($t['variants'])) $t['variants'] = array();

    $mine[] = $now;
    $store['rate'][$voter] = $mine;
    $dirty = true;

    $already = in_array($voter, $t['voters'], true);
    if (!$already) {
      if (count($t['voters']) < VR_MAX_VOTERS) $t['voters'][] = $voter;
      $t['count'] = (int)$t['count'] + 1;
      $t['last'] = $now;
      if ($subject !== '') {
        $t['subjects'][$subject] = (isset($t['subjects'][$subject]) ? (int)$t['subjects'][$subject] : 0) + 1;
      }
      $wording = vr_lower($topic);
      if (isset($t['variants'][$wording])) {
        $t['variants'][$wording] = (int)$t['variants'][$wording] + 1;
      } elseif (count($t['variants']) < VR_MAX_VARIANTS) {
        $t['variants'][$wording] = 1;
      }
    }
    $store['topics'][$key] = $t;

    return array('ok' => true, 'count' => (int)$t['count'], 'already' => $already);
  });
}

function vr_remove_topic($key) {
  return vr_update_store(function (&$store, &$dirty) use ($key) {
    if (isset($store['topics'][$key])) {
      unset($store['topics'][$key]);
      $dirty = true;
      return array('ok' => true);
    }
    return array('ok' => false, 'error' => 'missing');
  });
}

// Topics sorted by most requested, then most recent.
function vr_ranked_topics() {
  $store = vr_read_store();
  $rows = array();
  foreach ($store['topics'] as $key => $t) {
    if (!is_array($t)) continue;
    $rows[] = array(
      'key'      => (string)$key,
      'label'    => isset($t['label']) ? (string)$t['label'] : (string)$key,
      'count'    => isset($t['count']) ? (int)$t['count'] : 0,
      'first'    => isset($t['first']) ? (int)$t['first'] : 0,
      'last'     => isset($t['last']) ? (int)$t['last'] : 0,
      'subjects' => (isset($t['subjects']) && is_array($t['subjects'])) ? $t['subjects'] : array(),
      'variants' => (isset($t['variants']) && is_array($t['variants'])) ? $t['variants'] : array(),
    );
  }
  usort($rows, function ($a, $b) {
    if ($a['count'] !== $b['count']) return $b['count'] - $a['count'];
    return $b['last'] - $a['last'];
  });
  return $rows;
}
