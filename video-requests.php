<?php
// ===================================================================
// video-requests.php
// Admin view: the video topics students have asked for, most requested
// first. Uses the same login as admin.php (sign in there first).
//
//   GET  video-requests.php              ranked list
//   GET  video-requests.php?format=csv   same list as a spreadsheet
//   POST action=remove, key, csrf        take a topic off the list
// ===================================================================

require __DIR__ . '/compat.php';
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/video_requests_lib.php';

codex_session_start();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');

function vr_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function vr_ago($ts, $now) {
  $d = max(0, $now - (int)$ts);
  if ($d < 90) return 'just now';
  if ($d < 3600) return floor($d / 60) . ' min ago';
  if ($d < 86400) { $h = (int)floor($d / 3600); return $h . ($h === 1 ? ' hour ago' : ' hours ago'); }
  if ($d < 86400 * 60) { $n = (int)floor($d / 86400); return $n . ($n === 1 ? ' day ago' : ' days ago'); }
  return gmdate('M j, Y', (int)$ts);
}

// Keep spreadsheet apps from running a cell as a formula
function vr_csv_cell($s) {
  $s = (string)$s;
  if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false) $s = "'" . $s;
  return $s;
}

$signedIn = !empty($_SESSION['admin_ok']);

if (!$signedIn) {
  http_response_code(403);
  ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Video Requests | Office Hours</title>
<style>
  body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b1020;color:#e9eefc;font-family:"Helvetica Neue",Helvetica,Arial,"Liberation Sans",sans-serif;font-size:16px;line-height:24px;-webkit-font-smoothing:antialiased}
  .card{max-width:360px;margin:24px;padding:24px;background:#10172b;border:1px solid rgba(233,238,252,.08);border-radius:16px}
  h1{margin:0 0 8px;font-size:20px;line-height:28px}
  p{margin:0 0 20px;color:#a4b1d1}
  a{display:inline-flex;align-items:center;height:44px;padding:0 20px;border-radius:10px;background:#dcb85c;color:#1a1405;font-weight:600;text-decoration:none}
  a:hover{background:#e6c670}
  a:focus-visible{outline:2px solid #e9eefc;outline-offset:2px}
</style>
</head>
<body>
  <div class="card">
    <h1>Admins only</h1>
    <p>Sign in on the admin panel, then come back to this page.</p>
    <a href="admin.php">Go to admin sign-in</a>
  </div>
<footer class="site-legal" style="position:fixed;left:0;right:0;bottom:0;padding:12px 16px 16px;text-align:center;font:13px/20px 'Helvetica Neue',Helvetica,Arial,sans-serif;opacity:.8">
  <a href="https://www.actualeducation.net/privacy" style="color:inherit;text-decoration:underline">Privacy Policy</a> &middot;
  <a href="https://www.actualeducation.net/terms" style="color:inherit;text-decoration:underline">Terms of Service</a>
</footer>
</body>
</html>
<?php
  exit;
}

if (empty($_SESSION['vr_admin_csrf'])) {
  $_SESSION['vr_admin_csrf'] = bin2hex(secure_random_bytes(16));
}
$csrf = $_SESSION['vr_admin_csrf'];

// ---------- Remove a topic (made the video, or it is junk) ----------
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $sent = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
  $action = isset($_POST['action']) ? $_POST['action'] : '';
  $key = isset($_POST['key']) && is_string($_POST['key']) ? $_POST['key'] : '';
  $flash = 'error';
  if ($sent !== '' && hash_equals($csrf, $sent) && $action === 'remove' && $key !== '') {
    $r = vr_remove_topic($key);
    $flash = !empty($r['ok']) ? 'removed' : 'missing';
  }
  header('Location: video-requests.php?done=' . $flash, true, 303);
  exit;
}

$rows = vr_ranked_topics();
$now = time();

// ---------- Spreadsheet download ----------
if (isset($_GET['format']) && $_GET['format'] === 'csv') {
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="video-requests-' . gmdate('Y-m-d') . '.csv"');
  $out = fopen('php://output', 'w');
  fputcsv($out, array('rank', 'topic', 'requests', 'classes', 'other_wordings', 'first_requested_utc', 'last_requested_utc'));
  foreach ($rows as $i => $r) {
    $classes = array();
    arsort($r['subjects']);
    foreach ($r['subjects'] as $name => $n) { $classes[] = $name . ' (' . (int)$n . ')'; }
    $wordings = array();
    foreach ($r['variants'] as $text => $n) {
      if ((string)$text !== vr_lower($r['label'])) $wordings[] = (string)$text;
    }
    fputcsv($out, array(
      $i + 1,
      vr_csv_cell($r['label']),
      $r['count'],
      vr_csv_cell(implode('; ', $classes)),
      vr_csv_cell(implode('; ', $wordings)),
      $r['first'] ? gmdate('Y-m-d H:i', $r['first']) : '',
      $r['last'] ? gmdate('Y-m-d H:i', $r['last']) : '',
    ));
  }
  fclose($out);
  exit;
}

$totalRequests = 0;
foreach ($rows as $r) { $totalRequests += $r['count']; }
$topCount = $rows ? max(1, $rows[0]['count']) : 1;

$done = isset($_GET['done']) ? $_GET['done'] : '';
$notice = '';
if ($done === 'removed') $notice = 'Topic removed from the list.';
if ($done === 'missing') $notice = 'That topic was already gone.';
if ($done === 'error')   $notice = 'That did not go through. Reload the page and try again.';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Video Requests | Office Hours</title>
<link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png">
<link rel="icon" type="image/png" sizes="192x192" href="assets/favicon-192.png">
<style>
  :root{
    --bg:#0b1020; --card:#10172b; --raised:#172038; --raised-hover:#1c2743;
    --line:rgba(233,238,252,.08); --line-strong:rgba(233,238,252,.16);
    --text:#e9eefc; --text-2:#a4b1d1; --text-3:#8391b3;
    --accent:#dcb85c; --accent-soft:rgba(220,184,92,.14);
    --error:#ff8a8a;
    --ease:cubic-bezier(.22,1,.36,1);
    --sans:"Helvetica Neue",Helvetica,Arial,"Liberation Sans",sans-serif;
  }
  *,*::before,*::after{box-sizing:border-box}
  html{-webkit-text-size-adjust:100%}
  body{margin:0;background:var(--bg);color:var(--text);font-family:var(--sans);font-size:16px;line-height:24px;-webkit-font-smoothing:antialiased}
  a{color:inherit}
  a:focus-visible,button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}

  .container{max-width:960px;margin:0 auto;padding:32px 24px 48px}

  .topline{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:40px}
  .wordmark{display:flex;align-items:center;gap:12px;font-size:15px;line-height:20px;font-weight:500;color:var(--text-2);text-decoration:none}
  .wordmark img{display:block;width:auto;height:28px}
  .wordmark span{padding-left:12px;border-left:1px solid var(--line-strong)}
  .nav{display:flex;gap:4px}
  .nav a{display:inline-flex;align-items:center;min-height:36px;padding:0 12px;border-radius:10px;color:var(--text-2);font-size:15px;line-height:20px;font-weight:500;text-decoration:none;white-space:nowrap;transition:background-color .15s var(--ease),color .15s var(--ease)}
  .nav a:hover{background:var(--raised);color:var(--text)}

  .head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:24px}
  h1{margin:0 0 4px;font-size:32px;line-height:36px;font-weight:700;letter-spacing:-.01em}
  .summary{margin:0;color:var(--text-2);font-variant-numeric:tabular-nums}
  .download{display:inline-flex;align-items:center;height:40px;padding:0 16px;border-radius:10px;background:var(--raised);border:1px solid var(--line);color:var(--text);font-size:15px;line-height:20px;font-weight:500;text-decoration:none;transition:background-color .15s var(--ease),border-color .15s var(--ease)}
  .download:hover{background:var(--raised-hover);border-color:var(--line-strong)}

  .notice{margin:0 0 16px;padding:12px 16px;border-radius:10px;background:var(--raised);border:1px solid var(--line);color:var(--text-2);font-size:15px;line-height:20px}

  .empty{padding:48px 24px;background:var(--card);border:1px solid var(--line);border-radius:16px;text-align:center}
  .empty h2{margin:0 0 4px;font-size:18px;line-height:24px;font-weight:600}
  .empty p{margin:0;color:var(--text-2)}
  .empty a{color:var(--accent)}

  .list{margin:0;padding:0;list-style:none;background:var(--card);border:1px solid var(--line);border-radius:16px;overflow:hidden}
  .row{display:grid;grid-template-columns:40px minmax(0,1fr) 168px 120px 88px;align-items:center;gap:16px;padding:16px 20px;border-top:1px solid var(--line)}
  .row:first-child{border-top:0}
  .row.cols{padding-top:12px;padding-bottom:12px;font-size:13px;line-height:16px;color:var(--text-3)}
  .rank{color:var(--text-3);font-variant-numeric:tabular-nums}
  .topic-name{margin:0;font-size:16px;line-height:24px;font-weight:600;overflow-wrap:anywhere}
  .meta{margin:2px 0 0;font-size:13px;line-height:20px;color:var(--text-3);overflow-wrap:anywhere}
  .count{display:flex;align-items:center;gap:12px;font-variant-numeric:tabular-nums}
  .count b{min-width:28px;font-size:18px;line-height:24px;font-weight:700;text-align:right}
  .bar{flex:1;height:6px;border-radius:3px;background:var(--line)}
  .bar i{display:block;height:100%;min-width:6px;border-radius:3px;background:var(--accent)}
  .when{font-size:14px;line-height:20px;color:var(--text-2);font-variant-numeric:tabular-nums}
  .row form{margin:0;justify-self:end}
  .remove{height:36px;padding:0 12px;border-radius:10px;background:transparent;border:1px solid var(--line-strong);color:var(--text-2);font:inherit;font-size:14px;line-height:20px;font-weight:500;cursor:pointer;transition:background-color .15s var(--ease),color .15s var(--ease),border-color .15s var(--ease)}
  .remove:hover{background:rgba(255,138,138,.10);border-color:rgba(255,138,138,.45);color:var(--error)}

  .help{margin:16px 0 0;font-size:13px;line-height:20px;color:var(--text-3)}

  @media (max-width:719.98px){
    .container{padding:16px 16px 32px}
    .topline{margin-bottom:24px}
    .wordmark img{height:24px}
    h1{font-size:24px;line-height:28px}
    .row.cols{display:none}
    .row{grid-template-columns:28px minmax(0,1fr) auto;gap:8px 12px;padding:16px}
    .row .count{grid-column:2 / 3;grid-row:2}
    .row .when{grid-column:2 / 3;grid-row:3;font-size:13px}
    .row form{grid-column:3;grid-row:1 / span 3;align-self:center}
    .bar{max-width:120px}
  }
  @media (prefers-reduced-motion:reduce){ .nav a,.download,.remove{transition:none} }
</style>
</head>
<body>
<div class="container">
  <div class="topline">
    <a class="wordmark" href="./"><img src="assets/actual-logo-white.webp" alt="Actual" width="118" height="28"><span>Office Hours</span></a>
    <nav class="nav" aria-label="Admin">
      <a href="admin.php">Queue admin</a>
      <a href="shorts.html" target="_blank" rel="noopener">Shorts library</a>
    </nav>
  </div>

  <div class="head">
    <div>
      <h1>Video requests</h1>
      <p class="summary"><?php
        if ($rows) {
          echo (int)$totalRequests . ($totalRequests === 1 ? ' request' : ' requests') . ' across ' . count($rows) . (count($rows) === 1 ? ' topic' : ' topics') . ', most requested first';
        } else {
          echo 'Topics students ask for on the shorts library page';
        }
      ?></p>
    </div>
    <?php if ($rows): ?><a class="download" href="video-requests.php?format=csv">Download CSV</a><?php endif; ?>
  </div>

  <?php if ($notice !== ''): ?><p class="notice" role="status"><?php echo vr_h($notice); ?></p><?php endif; ?>

  <?php if (!$rows): ?>
    <div class="empty">
      <h2>No requests yet</h2>
      <p>When a student can't find a topic on the <a href="shorts.html" target="_blank" rel="noopener">shorts library</a> and asks for it, it shows up here.</p>
    </div>
  <?php else: ?>
    <ol class="list">
      <li class="row cols" aria-hidden="true">
        <span>#</span><span>Topic</span><span>Students asking</span><span>Last asked</span><span></span>
      </li>
      <?php foreach ($rows as $i => $r):
        $classes = array();
        arsort($r['subjects']);
        foreach ($r['subjects'] as $name => $n) { $classes[] = $name . ((int)$n > 1 ? ' × ' . (int)$n : ''); }
        $wordings = array();
        foreach ($r['variants'] as $text => $n) {
          if ((string)$text !== vr_lower($r['label'])) $wordings[] = '“' . (string)$text . '”';
        }
        $meta = array();
        if ($classes) $meta[] = implode(', ', $classes);
        if ($wordings) $meta[] = 'Also asked as ' . implode(', ', $wordings);
        $pct = max(4, (int)round(100 * $r['count'] / $topCount));
      ?>
      <li class="row">
        <span class="rank"><?php echo $i + 1; ?></span>
        <div>
          <p class="topic-name"><?php echo vr_h($r['label']); ?></p>
          <?php if ($meta): ?><p class="meta"><?php echo vr_h(implode(' · ', $meta)); ?></p><?php endif; ?>
        </div>
        <div class="count" aria-label="<?php echo (int)$r['count']; ?> students asking">
          <b><?php echo (int)$r['count']; ?></b>
          <span class="bar"><i style="width:<?php echo $pct; ?>%"></i></span>
        </div>
        <span class="when" title="<?php echo $r['last'] ? vr_h(gmdate('M j, Y g:i A', $r['last']) . ' UTC') : ''; ?>"><?php echo vr_h(vr_ago($r['last'], $now)); ?></span>
        <form method="post" action="video-requests.php" onsubmit="return confirm('Remove this topic and its request count?');">
          <input type="hidden" name="csrf" value="<?php echo vr_h($csrf); ?>">
          <input type="hidden" name="action" value="remove">
          <input type="hidden" name="key" value="<?php echo vr_h($r['key']); ?>">
          <button type="submit" class="remove" aria-label="Remove <?php echo vr_h($r['label']); ?>">Remove</button>
        </form>
      </li>
      <?php endforeach; ?>
    </ol>
    <p class="help">Each student counts once per topic. Similar wordings are grouped together. Remove a topic once the video is made, or if it is junk.</p>
  <?php endif; ?>
</div>
<footer class="site-legal" style="width:100%;flex-basis:100%;margin:0 auto;padding:20px 16px 28px;text-align:center;font:13px/20px 'Helvetica Neue',Helvetica,Arial,sans-serif;opacity:.8">
  <a href="https://www.actualeducation.net/privacy" style="color:inherit;text-decoration:underline">Privacy Policy</a> &middot;
  <a href="https://www.actualeducation.net/terms" style="color:inherit;text-decoration:underline">Terms of Service</a>
</footer>
</body>
</html>
