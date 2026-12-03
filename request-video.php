<?php
// ===================================================================
// request-video.php
// Students ask for a short on a topic that is not in the library yet.
//
//   GET  request-video.php?action=csrf   -> { "token": "..." }
//   POST request-video.php               -> { "ok": true, "count": N, "already": bool }
//        fields: topic, subject (optional), csrf, website (honeypot)
//
// Requests are counted per topic in logs/video_requests.json and shown
// to admins in video-requests.php. Nothing submitted here is ever shown
// to other students.
// ===================================================================

require __DIR__ . '/compat.php';
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/video_requests_lib.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function vr_reply($status, $payload) {
  http_response_code($status);
  echo json_encode($payload);
  exit;
}

codex_session_start();

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
  if (isset($_GET['action']) && $_GET['action'] === 'csrf') {
    if (empty($_SESSION['vr_csrf'])) {
      $_SESSION['vr_csrf'] = bin2hex(secure_random_bytes(16));
    }
    vr_reply(200, array('token' => $_SESSION['vr_csrf']));
  }
  vr_reply(400, array('ok' => false, 'error' => 'bad_request'));
}

if ($method !== 'POST') {
  header('Allow: GET, POST');
  vr_reply(405, array('ok' => false, 'error' => 'method'));
}

// ---- CSRF ----
$sent = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
$expected = isset($_SESSION['vr_csrf']) && is_string($_SESSION['vr_csrf']) ? $_SESSION['vr_csrf'] : '';
if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
  vr_reply(403, array('ok' => false, 'error' => 'csrf', 'message' => 'Your session expired. Please try again.'));
}

// ---- Honeypot: bots fill every field. Pretend it worked. ----
if (isset($_POST['website']) && $_POST['website'] !== '') {
  vr_reply(200, array('ok' => true, 'count' => 1, 'already' => false));
}

// ---- Topic ----
$topic = isset($_POST['topic']) && is_string($_POST['topic']) ? vr_clean_text($_POST['topic']) : '';
$len = vr_length($topic);
if ($len < VR_TOPIC_MIN) {
  vr_reply(400, array('ok' => false, 'error' => 'topic', 'message' => 'Tell us the topic you need, like "chain rule" or "friction".'));
}
if ($len > VR_TOPIC_MAX) {
  vr_reply(400, array('ok' => false, 'error' => 'topic', 'message' => 'Keep the topic under ' . VR_TOPIC_MAX . ' characters.'));
}
if (!preg_match('/\p{L}/u', $topic)) {
  vr_reply(400, array('ok' => false, 'error' => 'topic', 'message' => 'Tell us the topic you need, like "chain rule" or "friction".'));
}
if (preg_match('~https?:|www\.|://|\.(?:com|net|org|gg|io|ru|xyz|ly)\b~i', $topic)) {
  vr_reply(400, array('ok' => false, 'error' => 'topic', 'message' => 'Just the topic name, no links.'));
}

// ---- Class (optional) ----
$subject = isset($_POST['subject']) && is_string($_POST['subject']) ? trim($_POST['subject']) : '';
if (!in_array($subject, vr_subjects(), true)) $subject = '';

$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
$result = vr_add_request($topic, $subject, $ip, time());

if (!empty($result['ok'])) {
  vr_reply(200, array('ok' => true, 'count' => (int)$result['count'], 'already' => !empty($result['already'])));
}

$error = isset($result['error']) ? $result['error'] : 'storage';
if ($error === 'rate') {
  vr_reply(429, array('ok' => false, 'error' => 'rate', 'message' => 'That is a lot of requests. Try again in a little while.'));
}
if ($error === 'full') {
  vr_reply(503, array('ok' => false, 'error' => 'full', 'message' => 'Our request list is full right now. Tell us in Discord instead.'));
}
if ($error === 'topic') {
  vr_reply(400, array('ok' => false, 'error' => 'topic', 'message' => 'Tell us the topic you need, like "chain rule" or "friction".'));
}
vr_reply(500, array('ok' => false, 'error' => 'storage', 'message' => 'We could not save that. Please try again.'));
