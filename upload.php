<?php
/**
 * upload.php — PHP 5.6 compatible
 * - Saves to uploadedImages/
 * - Appends to submit/logs/submissions.json with *many* compatible keys:
 *   user/name/username, time/ts/date/datetime/iso (+ timestamp unix),
 *   file/filename/image and path
 * - Discord forwarder best-effort via local fwdDiscord.php (HTTP or include),
 *   optional direct webhook if you define DISCORD_WEBHOOK
 * - Guards: queue cap, per-IP cooldown, per-IP active queue cap, CSRF, honeypot, size/MIME/image checks, de-dup
 * - Returns a pretty HTML page (restored) on POST; JSON only for ?action=csrf
 */

/* ===================== CONFIG ===================== */
define('MAX_QUEUE', 99);
define('MIN_SECONDS_BETWEEN', 30);
define('MAX_ACTIVE_PER_IP', 2);
define('MAX_ACTIVE_PER_CLIENT', 2);
define('CLIENT_COOKIE_NAME', 'submit_client_id');
define('CLIENT_COOKIE_TTL', 2592000);

define('BASE_DIR', __DIR__);                         // /.../submit
define('IMAGE_DIR', BASE_DIR . '/uploadedImages');   // images dir
define('LOGS_DIR',  BASE_DIR . '/logs');             // logs dir
define('SUBMISSIONS_JSON', LOGS_DIR . '/submissions.json'); // queue file
define('RATE_DIR',  BASE_DIR . '/rate_limit');       // per-IP stamps
define('HASH_PREFIX', LOGS_DIR . '/.hash-');         // de-dup markers
define('ERROR_LOG_FILE', LOGS_DIR . '/upload_error.log');

@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
@ini_set('error_log', LOGS_DIR . '/php_error.log');

@mkdir(IMAGE_DIR, 0755, true);
@mkdir(LOGS_DIR,  0755, true);
@mkdir(RATE_DIR,  0755, true);

require_once __DIR__ . '/vote_state.php';
require_once __DIR__ . '/session_bootstrap.php';
require_once __DIR__ . '/homework_classifier.php';

/* Optional direct webhook fallback
// define('DISCORD_WEBHOOK', 'https://discord.com/api/webhooks/XXXX/XXXXX');
*/

/* ===================== UTILS / POLYFILLS ===================== */
function _dbg($msg, $ctx = array()) {
  $line = '['.date('Y-m-d H:i:s')."] ".$msg.(empty($ctx)?'':' '.json_encode($ctx))."\n";
  @file_put_contents(ERROR_LOG_FILE, $line, FILE_APPEND);
}
function h($s){ return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

if (!function_exists('hash_equals')) {
  function hash_equals($a, $b) {
    if (!is_string($a) || !is_string($b)) return false;
    $la = strlen($a); $lb = strlen($b);
    $status = $la ^ $lb; $res = 0;
    for ($i=0; $i<$lb; $i++) $res |= ord($a[$i % $la]) ^ ord($b[$i]);
    return ($status === 0) && ($res === 0);
  }
}

function random_bytes_56($len) {
  if ($len <= 0) return '';
  if (function_exists('openssl_random_pseudo_bytes')) {
    $strong=false; $raw=openssl_random_pseudo_bytes($len,$strong);
    if ($raw !== false && $strong === true) return $raw;
  }
  $buf=''; for($i=0;$i<$len;$i++) $buf.=chr(mt_rand(0,255));
  return $buf;
}

function csrf_token_generate() {
  if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes_56(16));
  return $_SESSION['csrf'];
}

function ip_key($ip){ return str_replace(array(':','.'), '-', (string)$ip); }
function client_key($clientId){ return preg_replace('/[^a-f0-9]/', '', strtolower((string)$clientId)); }
function set_cookie_compat($name, $value, $expires) {
  $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  if (PHP_VERSION_ID >= 70300) {
    return setcookie($name, $value, array(
      'expires'  => (int)$expires,
      'path'     => '/',
      'secure'   => $secure,
      'httponly' => true,
      'samesite' => 'Lax'
    ));
  }

  $path = '/; samesite=Lax';
  return setcookie($name, $value, (int)$expires, $path, '', $secure, true);
}
function get_or_create_client_id() {
  $raw = isset($_COOKIE[CLIENT_COOKIE_NAME]) ? (string)$_COOKIE[CLIENT_COOKIE_NAME] : '';
  $clientId = client_key($raw);
  if (strlen($clientId) < 24) {
    $clientId = bin2hex(random_bytes_56(18));
  }
  set_cookie_compat(CLIENT_COOKIE_NAME, $clientId, time() + CLIENT_COOKIE_TTL);
  $_COOKIE[CLIENT_COOKIE_NAME] = $clientId;
  return $clientId;
}
/** return array(allowed,bool|int retry_after) — fails open if rate_limit dir is unwritable */
function ip_rate_allow($ip,$cooldown){
  $fn=RATE_DIR.'/'.ip_key($ip).'.txt'; $now=time();
  $fh=@fopen($fn,'c+');
  if(!$fh){
    _dbg('rate_limit: cannot open file (permissions?)', array('file'=>$fn, 'dir_writable'=>is_writable(RATE_DIR)));
    return array(true,0); // fail open — let the user through
  }
  if(!flock($fh,LOCK_EX)){ fclose($fh); return array(true,0); }
  $prev=0; $sz=@filesize($fn); if($sz && $sz>0) $prev=(int)trim(fread($fh,$sz));
  if($prev && ($now-$prev)<$cooldown){
    $retry=max(1,$cooldown-($now-$prev)); flock($fh,LOCK_UN); fclose($fh);
    return array(false,$retry);
  }
  ftruncate($fh,0); rewind($fh); fwrite($fh,(string)$now); fflush($fh);
  flock($fh,LOCK_UN); fclose($fh); return array(true,0);
}
/** return array(allowed,bool|int retry_after) — same behavior as ip_rate_allow */
function client_rate_allow($clientId,$cooldown){
  $key = client_key($clientId);
  if ($key === '') return array(true,0);
  $fn = RATE_DIR.'/.client-'.$key.'.txt'; $now=time();
  $fh=@fopen($fn,'c+');
  if(!$fh){
    _dbg('client_rate_limit: cannot open file (permissions?)', array('file'=>$fn, 'dir_writable'=>is_writable(RATE_DIR)));
    return array(true,0);
  }
  if(!flock($fh,LOCK_EX)){ fclose($fh); return array(true,0); }
  $prev=0; $sz=@filesize($fn); if($sz && $sz>0) $prev=(int)trim(fread($fh,$sz));
  if($prev && ($now-$prev)<$cooldown){
    $retry=max(1,$cooldown-($now-$prev)); flock($fh,LOCK_UN); fclose($fh);
    return array(false,$retry);
  }
  ftruncate($fh,0); rewind($fh); fwrite($fh,(string)$now); fflush($fh);
  flock($fh,LOCK_UN); fclose($fh); return array(true,0);
}

/** Purge rate_limit and hash dedup files older than 7 days. Runs at most once per hour. */
function rate_limit_cleanup(){
  $marker = RATE_DIR . '/.last_cleanup';
  $now = time();
  if (file_exists($marker) && ($now - (int)@filemtime($marker)) < 3600) return;
  @touch($marker);
  $maxAge = 7 * 86400;

  // Purge old rate_limit IP files
  $dh = @opendir(RATE_DIR);
  if ($dh) {
    while (($f = readdir($dh)) !== false) {
      if ($f[0] === '.') continue;
      $path = RATE_DIR . '/' . $f;
      if (is_file($path) && ($now - (int)@filemtime($path)) > $maxAge) {
        @unlink($path);
      }
    }
    closedir($dh);
  }

  // Purge old image dedup hash markers
  $dh = @opendir(LOGS_DIR);
  if ($dh) {
    while (($f = readdir($dh)) !== false) {
      if (strpos($f, '.hash-') !== 0) continue;
      $path = LOGS_DIR . '/' . $f;
      if (is_file($path) && ($now - (int)@filemtime($path)) > $maxAge) {
        @unlink($path);
      }
    }
    closedir($dh);
  }
}

function sniff_mime($tmp){
  $fi=finfo_open(FILEINFO_MIME_TYPE); $mime=finfo_file($fi,$tmp); finfo_close($fi); return $mime;
}
function ext_from_mime($m){
  switch($m){ case 'image/jpeg':return '.jpg'; case 'image/png':return '.png'; case 'image/gif':return '.gif'; case 'image/webp':return '.webp'; default:return ''; }
}

/* ===================== QUEUE HELPERS ===================== */
function queue_load_all(){
  if(!file_exists(SUBMISSIONS_JSON)) return array();
  $fh=@fopen(SUBMISSIONS_JSON,'r'); if(!$fh) return array();
  if(!flock($fh,LOCK_SH)){ fclose($fh); return array(); }
  $sz=@filesize(SUBMISSIONS_JSON);
  $raw=($sz && $sz>0)?fread($fh,$sz):''; flock($fh,LOCK_UN); fclose($fh);
  if($raw==='') return array();
  $arr=@json_decode($raw,true); return is_array($arr)?$arr:array();
}
function queue_save_all($list){
  $list = prepare_entries_for_voting(is_array($list) ? $list : array(), time());
  $tmp=SUBMISSIONS_JSON.'.tmp';
  $fh=@fopen($tmp,'w');
  if(!$fh){
    _dbg('queue_save_all: cannot create tmp file', array('tmp'=>$tmp, 'dir_writable'=>is_writable(dirname($tmp))));
    return false;
  }
  if(!flock($fh,LOCK_EX)){ fclose($fh); @unlink($tmp); return false; }
  fwrite($fh,json_encode($list)); fflush($fh); flock($fh,LOCK_UN); fclose($fh);
  if(!@rename($tmp,SUBMISSIONS_JSON)){
    _dbg('queue_save_all: rename failed', array('tmp'=>$tmp, 'dest'=>SUBMISSIONS_JSON));
    @unlink($tmp);
    return false;
  }
  return true;
}
function queue_count(){ $arr=queue_load_all(); return count($arr); }
function queue_count_by_ip($ip){
  $list = queue_load_all();
  $count = 0;
  foreach($list as $entry){
    if(isset($entry['ip']) && (string)$entry['ip'] === (string)$ip) $count++;
  }
  return $count;
}
function queue_count_by_client_id($clientId){
  $key = client_key($clientId);
  if ($key === '') return 0;
  $list = queue_load_all();
  $count = 0;
  foreach($list as $entry){
    if(isset($entry['client_id']) && client_key($entry['client_id']) === $key) $count++;
  }
  return $count;
}
function queue_active_count_by_owner($entry){
  $ownerKeys = vote_owner_keys($entry);
  if (count($ownerKeys) === 0) return 0;
  $ownerMap = array();
  foreach ($ownerKeys as $ownerKey) $ownerMap[$ownerKey] = true;
  $list = queue_load_all();
  $count = 0;
  foreach ($list as $queued) {
    if (!empty($queued['winner'])) continue;
    $queuedKeys = vote_owner_keys($queued);
    for ($i = 0; $i < count($queuedKeys); $i++) {
      if (isset($ownerMap[$queuedKeys[$i]])) {
        $count++;
        break;
      }
    }
  }
  return $count;
}
function queue_append_item($entry){
  $list=queue_load_all(); if(count($list)>=MAX_QUEUE) return false;
  $list[]=$entry; if(!queue_save_all($list)) return false;
  return array($list,count($list));
}

/* ===================== DISCORD FORWARDING ===================== */
function forward_via_http_local($absPath,$username){
  if(!function_exists('curl_init')) return false;
  $url=(isset($_SERVER['HTTPS'])&&$_SERVER['HTTPS']==='on'?'https://':'http://')
      .$_SERVER['HTTP_HOST'].rtrim(dirname($_SERVER['REQUEST_URI']),'/').'/fwdDiscord.php';
  $mime=sniff_mime($absPath);
  if(function_exists('curl_file_create')) $file=curl_file_create($absPath,$mime,basename($absPath));
  else $file=new CURLFile($absPath,$mime,basename($absPath));
  $payload=array('username'=>$username,'path'=>$absPath,'file'=>$file);
  $ch=curl_init(); curl_setopt_array($ch,array(
    CURLOPT_URL=>$url, CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload,
    CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>25, CURLOPT_HTTPHEADER=>array('Expect:')
  ));
  $res=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
  if($res===false || $code>=400){ _dbg('fwdDiscord HTTP failed',array('http'=>$code,'err'=>curl_error($ch),'resp'=>$res)); curl_close($ch); return false; }
  curl_close($ch); return true;
}
function forward_via_include($absPath,$username){
  // Disabled: fwdDiscord.php is a standalone endpoint and exits when included.
  // Keep upload flow stable by skipping include-based forwarding fallback.
  return false;
}
function forward_via_webhook($absPath,$username){
  if(!defined('DISCORD_WEBHOOK') || !function_exists('curl_init')) return false;
  $mime=sniff_mime($absPath);
  if(function_exists('curl_file_create')) $file=curl_file_create($absPath,$mime,basename($absPath));
  else $file=new CURLFile($absPath,$mime,basename($absPath));
  $payload=array('content'=>'**'.$username.'**','file'=>$file);
  $ch=curl_init(); curl_setopt_array($ch,array(
    CURLOPT_URL=>DISCORD_WEBHOOK, CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload,
    CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>25, CURLOPT_HTTPHEADER=>array('Expect:')
  ));
  $res=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
  if($res===false || $code>=400){ _dbg('webhook failed',array('http'=>$code,'err'=>curl_error($ch),'resp'=>$res)); curl_close($ch); return false; }
  curl_close($ch); return true;
}

/* ===================== USERNAME BAN LIST & HELPERS (PHP 5.6 safe) ===================== */
/* Keep your lists lowercase */
$BAD_WORDS_EXACT   = array('stfu','kys','nig','fck');
$BAD_WORDS_PARTIAL = array('faggot','retard','penis','vagina','pussy','cum','anal','bitch','jizz','whore','slut','queer','nigger','dildo','fucker','cock','semen','blowjob','dick','dicksuck','rape','fag','nigga','retarded','fags','faggots','ass','fuck','fucking','shit','retarted','jew','simp','hitler','adolf','simping','simp','jerk','masturbate','fap','porn','stfu','nut','cunt','funking','bitches','hoe','p0rn','onlyfans');

// --- Put this right after your $BAD_WORDS_* arrays ---
function bw_sanitize_exact_list($arr) {
  $out = array();
  foreach ($arr as $w) {
    $w = strtolower(trim($w));
    // remove any invisible / non-ASCII crud
    $w = preg_replace('/[^\x20-\x7E]/', '', $w);
    // keep only a-z0-9 tokens for EXACT list
    $w = preg_replace('/[^a-z0-9]+/', '', $w);
    if ($w !== '') $out[$w] = true;
  }
  return array_keys($out); // unique
}
function bw_sanitize_partial_list($arr) {
  $out = array();
  foreach ($arr as $w) {
    $w = strtolower(trim($w));
    $w = preg_replace('/[^\x20-\x7E]/', '', $w);           // strip non-ASCII
    $w = preg_replace('/[^a-z0-9]+/', '', $w);             // flatten like usernames
    if ($w !== '') $out[$w] = true;
  }
  return array_keys($out);
}

// Sanitize in-place:
$BAD_WORDS_EXACT   = bw_sanitize_exact_list($BAD_WORDS_EXACT);
$BAD_WORDS_PARTIAL = bw_sanitize_partial_list($BAD_WORDS_PARTIAL);

/* Lowercase + very light accent strip (ASCII fallback) */
function bw_lower($s) { return strtolower($s); }

/* Basic leet replacements to catch obfuscation */
function bw_leetmap($s) {
  $map = array(
    '4'=>'a','@'=>'a',
    '8'=>'b',
    '3'=>'e',
    '6'=>'g',
    '1'=>'i','!'=>'i','|'=>'i',
    '0'=>'o',
    '$'=>'s','5'=>'s',
    '7'=>'t',
    '2'=>'z'
  );
  return strtr($s, $map);
}

/* Collapse long repeats: fuuuuu -> fuu */
function bw_collapse_repeats($s) {
  return preg_replace('/([a-z0-9])\\1{2,}/', '$1$1', $s);
}

/* Strip all non-alphanumerics completely for partial matching */
function bw_strip_non_alnum($s) {
  return preg_replace('/[^a-z0-9]+/', '', $s);
}

/* Tokenize on non-alphanumerics for exact matching */
function bw_tokens($s) {
  $parts = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY);
  return $parts ? $parts : array();
}

/**
 * Returns array(true, $word, $mode) if banned, else array(false, '', '')
 */
function username_is_banned($rawName, $BAD_WORDS_EXACT, $BAD_WORDS_PARTIAL) {
  // normalize
  $name = bw_lower($rawName);
  $name = bw_leetmap($name);
  $name = bw_collapse_repeats($name);

  // EXACT: by tokens (so "ass hat" hits "ass" in exact if present)
  $tokens = bw_tokens($name);
  if ($tokens) {
    $set = array();
    foreach ($tokens as $t) $set[$t] = true;
    foreach ($BAD_WORDS_EXACT as $w) {
      if (isset($set[$w])) return array(true, $w, 'exact');
    }
  }

  // PARTIAL: remove all non-alnum and search
  $flat = bw_strip_non_alnum($name);
  foreach ($BAD_WORDS_PARTIAL as $w) {
    if ($w !== '' && strpos($flat, $w) !== false) {
      return array(true, $w, 'partial');
    }
  }

  return array(false, '', '');
}


/* ===================== ROUTING ===================== */
codex_session_start();
rate_limit_cleanup();
$clientId = get_or_create_client_id();

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
  $action = isset($_GET['action']) ? $_GET['action'] : '';

  // CSRF token (existing behavior)
  if ($action === 'csrf') {
    http_response_code(200);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array('token' => csrf_token_generate()));
    exit;
  }

  // Default GET response
  header('Content-Type: text/plain; charset=UTF-8');
  echo "upload.php ready. POST to upload, GET ?action=csrf for a token.\n";
  exit;
}

/* ===================== POST: UPLOAD FLOW ===================== */
$success = false; $msg = '';

// Honeypot
if (!empty($_POST['website'])) {
  http_response_code(400); $msg = 'Bad request.'; return render();
}

// CSRF
$csrfPost = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
$csrfSess = isset($_SESSION['csrf']) ? (string)$_SESSION['csrf'] : '';
if ($csrfPost === '' || $csrfSess === '' || !hash_equals($csrfSess, $csrfPost)) {
  $csrfReason = 'mismatch';
  if ($csrfPost === '') $csrfReason = 'missing_post';
  else if ($csrfSess === '') $csrfReason = 'missing_session';
  _dbg('csrf rejected', array(
    'reason'      => $csrfReason,
    'ip'          => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
    'ua'          => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
    'origin'      => isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '',
    'referer'     => isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '',
    'cookie_seen' => isset($_SERVER['HTTP_COOKIE']) ? 1 : 0
  ));
  http_response_code(403); $msg = 'Invalid security token.'; return render();
}

// Queue cap
if (queue_count() >= MAX_QUEUE) {
  http_response_code(503); $msg = 'Queue is full right now. Please try again later.'; return render();
}

// Per-IP cooldown
$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
list($okRL, $retryAfter) = ip_rate_allow($ip, MIN_SECONDS_BETWEEN);
if (!$okRL) {
  header('Retry-After: ' . (int)$retryAfter);
  http_response_code(429); $msg = 'Please wait '.(int)$retryAfter.' seconds before submitting again.'; return render();
}
list($okClientRL, $clientRetryAfter) = client_rate_allow($clientId, MIN_SECONDS_BETWEEN);
if (!$okClientRL) {
  header('Retry-After: ' . (int)$clientRetryAfter);
  http_response_code(429); $msg = 'Please wait '.(int)$clientRetryAfter.' seconds before submitting again.'; return render();
}

// Per-IP active queue cap
$activeForIp = queue_count_by_ip($ip);
if ($activeForIp >= MAX_ACTIVE_PER_IP) {
  http_response_code(429);
  $msg = 'You already have '.(int)$activeForIp.' questions in the queue. Please wait until one is solved before submitting another.';
  return render();
}
// Per-client active queue cap to stop proxy rotation from one browser/device.
$activeForClient = queue_count_by_client_id($clientId);
if ($activeForClient >= MAX_ACTIVE_PER_CLIENT) {
  http_response_code(429);
  $msg = 'You already have '.(int)$activeForClient.' questions in the queue. Please wait until one is solved before submitting another.';
  return render();
}

// Inputs
$username = isset($_POST['username']) ? trim($_POST['username']) : '';
if ($username === '') { http_response_code(400); $msg = 'Missing username.'; return render(); }

if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
  http_response_code(400); $msg = 'No image uploaded.'; return render();
}

// Validate
if ($_FILES['image']['size'] > 10*1024*1024) {
  http_response_code(413); $msg = 'File too large (max 10MB).'; return render();
}
$mime = sniff_mime($_FILES['image']['tmp_name']);
$allowed = array('image/jpeg','image/png','image/gif','image/webp');
if (!in_array($mime, $allowed, true)) {
  http_response_code(415); $msg = 'Unsupported file type.'; return render();
}
$img = @getimagesize($_FILES['image']['tmp_name']);
if ($img === false) {
  http_response_code(415); $msg = 'File is not a valid image.'; return render();
}

// De-dup during queue lifetime
$hash = sha1_file($_FILES['image']['tmp_name']);
$hashMarker = HASH_PREFIX.$hash;
if (file_exists($hashMarker)) {
  http_response_code(409); $msg = 'This image was already submitted.'; return render();
}
@touch($hashMarker);

// Check banlist on the raw input before sanitizing
$rawUsername = isset($_POST['username']) ? $_POST['username'] : '';
list($blocked, $hit, $mode) = username_is_banned($rawUsername, $BAD_WORDS_EXACT, $BAD_WORDS_PARTIAL);
_dbg('ban decision', array('blocked'=>$blocked, 'hit'=>$hit, 'mode'=>$mode));

if ($blocked) {
  _dbg('username blocked', array('username'=>$rawUsername));
  http_response_code(400);
  $msg = 'That username is not allowed. Please choose a different one.';
  return render();
}

// Sanitize for storage
$username = substr(preg_replace('/[^\w\s\.\-\@\#]/', '', $rawUsername), 0, 60);

if ($username === '') {
  http_response_code(400);
  $msg = 'Please enter a valid username.';
  return render();
}

// Save file
$ext = ext_from_mime($mime); if ($ext==='') $ext='.jpg';
$stamp = date('Ymd_His');
$rand  = bin2hex(random_bytes_56(6));
$base  = $stamp.'_'.$rand.$ext;
$dest  = rtrim(IMAGE_DIR,'/').'/'.$base;

if (!@move_uploaded_file($_FILES['image']['tmp_name'], $dest)) {
  @unlink($hashMarker); http_response_code(500); $msg='Could not save file.'; return render();
}
@chmod($dest, 0644);

// Server-side OpenAI classification hook. This runs after the upload has
// already passed local image validation, and before the entry is appended to
// the live queue. The result is stored for the admin console; the API key
// remains server-only in chatGPTKey.
$homeworkClassification = classifyHomeworkScreenshot($dest, array('mime' => $mime));

// Build entry with LOTS of compatible keys
$nowUnix = time();
$timeStr = date('Y-m-d H:i:s', $nowUnix);
$isoStr  = date('c', $nowUnix); // ISO-8601 with T

$entry = array(
  // user aliases
  'user'      => $username,
  'name'      => $username,
  'username'  => $username,

  // time aliases (strings + unix)
  'time'      => $timeStr,        // STRING for display
  'ts'        => $nowUnix,        // <-- unix seconds (what your JS expects)
  'date'      => $timeStr,
  'datetime'  => $timeStr,
  'iso'       => $isoStr,
  'timestamp' => $nowUnix,        // unix seconds (redundant alias)
  // file aliases
  'file'      => $base,
  'filename'  => $base,
  'image'     => $base,
  'path'      => 'uploadedImages/'.$base,

  // extras
  'mime'      => $mime,
  'ip'        => $ip,
  'client_id' => $clientId,
  'user_agent'=> isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : '',
  'referer'   => isset($_SERVER['HTTP_REFERER']) ? substr((string)$_SERVER['HTTP_REFERER'], 0, 255) : '',
  'hash'      => $hash
);
$entry['vote_base_votes'] = queue_active_count_by_owner($entry) > 0 ? 0 : 10;
if (isset($homeworkClassification['ok']) && $homeworkClassification['ok'] && isset($homeworkClassification['classification'])) {
  $entry['homework_classification'] = $homeworkClassification['classification'];
  if (classification_has_unreadable_problem_text($homeworkClassification['classification'])) {
    $entry['classification_default_rate'] = true;
    $entry['homework_classification_default_rate'] = true;
  }
} else if (isset($homeworkClassification['error']) && is_array($homeworkClassification['error'])) {
  $entry['homework_classification_error'] = array(
    'code' => isset($homeworkClassification['error']['code']) ? $homeworkClassification['error']['code'] : 'classification_failed',
    'message' => isset($homeworkClassification['error']['message']) ? $homeworkClassification['error']['message'] : 'Classification failed.'
  );
  _dbg('homework classification failed', $entry['homework_classification_error']);
}

// Append to queue
$res = queue_append_item($entry);
if ($res === false) {
  @unlink($dest); @unlink($hashMarker);
  http_response_code(500); $msg='Could not record submission.'; return render();
}
list($newList, $position) = $res;

// Forward to Discord (best-effort)
$abs = $dest;
$okFwd = forward_via_http_local($abs,$username) || forward_via_include($abs,$username) || forward_via_webhook($abs,$username);
if (!$okFwd) { _dbg('Discord forward failed', array('file'=>$base,'user'=>$username)); }

// Success
$success = true;
http_response_code(200);
$msg = 'Submission received. You are #'.$position.' in the queue.';
return render();


/* ===================== VIEW: PRETTY RESPONSE ===================== */
function render(){
  global $success, $msg, $position, $base;
  // Google Ads de-dup ID for this submission: a hash of the stored file name,
  // which is random per upload. Nothing about the student goes into it.
  $conversionId = ($success && isset($base) && $base !== '') ? substr(hash('sha256', (string)$base), 0, 32) : '';
  // Place in the queue, shown large on success. 0 means "not known".
  $queuePosition = ($success && isset($position) && (int)$position > 0) ? (int)$position : 0;
  // --------------------------- RESPONSE --------------------------------
  ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title><?php echo $success ? 'Screenshot received' : 'Upload failed'; ?> | Office Hours</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png">
  <link rel="icon" type="image/png" sizes="192x192" href="assets/favicon-192.png">
  <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
  <style>
    /* Tokens shared with the submit and queue pages */
    :root{
      --bg:           #0b1020;
      --card:         #10172b;
      --raised:       #172038;
      --raised-hover: #1c2743;
      --line:         rgba(233,238,252,.08);
      --line-strong:  rgba(233,238,252,.16);
      --text:   #e9eefc;
      --text-2: #a4b1d1;
      --text-3: #8391b3;
      --accent:       #dcb85c;
      --accent-hover: #e6c670;
      --accent-ink:   #1a1405;
      --ok:  #42c17b;
      --err: #ff6b6b;
      --ease: cubic-bezier(.22,1,.36,1);
      --sans: "Helvetica Neue", Helvetica, Arial, "Liberation Sans", sans-serif;
    }
    *, *::before, *::after { box-sizing: border-box; }
    html, body { height: 100%; }
    html { -webkit-text-size-adjust: 100%; }
    body{
      margin: 0;
      display: flex;
      flex-direction: column;
      background: var(--bg);
      color: var(--text);
      font-family: var(--sans);
      font-size: 16px;
      line-height: 24px;
      -webkit-font-smoothing: antialiased;
    }

    .top { padding: 24px 24px 0; }
    .wordmark{
      display: inline-flex;
      align-items: center;
      gap: 12px;
      color: var(--text-2);
      font-size: 15px;
      line-height: 20px;
      font-weight: 500;
      text-decoration: none;
      border-radius: 4px;
    }
    .wordmark img { display: block; width: auto; height: 28px; }
    .wordmark span { padding-left: 12px; border-left: 1px solid var(--line-strong); }

    .center{
      flex: 1;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 32px 24px 64px;
    }
    .wrap{
      width: 100%;
      max-width: 560px;
      padding: 32px;
      background: var(--card);
      border: 1px solid var(--line);
      border-radius: 16px;
    }

    /* Small status mark: green tick or red cross */
    .badge{
      display: flex;
      align-items: center;
      justify-content: center;
      width: 40px;
      height: 40px;
      margin-bottom: 16px;
      border-radius: 10px;
      color: var(--err);
      background: rgba(255,107,107,.12);
    }
    .badge.ok { color: var(--ok); background: rgba(66,193,123,.12); }
    .badge svg { width: 18px; height: 18px; }

    h1{
      margin: 0 0 12px;
      font-size: 32px;
      line-height: 36px;
      font-weight: 700;
      letter-spacing: -.01em;
    }
    h1 .pos { color: var(--accent); font-variant-numeric: tabular-nums; }
    p { margin: 0 0 12px; color: var(--text-2); }
    p.lead { color: var(--text); font-size: 18px; line-height: 28px; }
    p strong { color: var(--text); font-weight: 600; }
    .wrap p:last-of-type { margin-bottom: 0; }

    .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 24px; }
    a.btn{
      display: inline-flex;
      align-items: center;
      justify-content: center;
      height: 44px;
      padding: 0 20px;
      border: 1px solid var(--line-strong);
      border-radius: 10px;
      background: var(--raised);
      color: var(--text);
      font-size: 15px;
      line-height: 20px;
      font-weight: 600;
      text-decoration: none;
      transition: background-color .15s var(--ease), border-color .15s var(--ease), transform .15s var(--ease);
    }
    a.btn:hover { background: var(--raised-hover); }
    a.btn:active { transform: scale(.98); }
    a.btn.primary{
      border-color: transparent;
      background: var(--accent);
      color: var(--accent-ink);
      box-shadow: inset 0 1px 0 rgba(255,255,255,.25), 0 4px 16px rgba(220,184,92,.32);
    }
    a.btn.primary:hover { background: var(--accent-hover); }

    /* Colour-coded secondary buttons: Discord's own blue, green to submit, cyan for the queue */
    a.btn.discord, a.btn.again, a.btn.queue{
      border-color: transparent;
      box-shadow: inset 0 1px 0 rgba(255,255,255,.2);
    }
    a.btn.discord { background: #5865f2; color: #fff; }
    a.btn.discord:hover { background: #6a76f4; }
    a.btn.again { background: #42c17b; color: #07120c; }
    a.btn.again:hover { background: #51cd88; }
    a.btn.queue { background: #42c1e0; color: #062133; }
    a.btn.queue:hover { background: #5ccbe6; }
    /* After a successful upload the queue button glows, to pull people to it */
    a.btn.primary.pulse { animation: uploadGlow 1.8s ease-in-out infinite; }
    @keyframes uploadGlow {
      0%, 100% { box-shadow: inset 0 1px 0 rgba(255,255,255,.25), 0 4px 16px rgba(220,184,92,.32); filter: brightness(1); }
      50%      { box-shadow: inset 0 1px 0 rgba(255,255,255,.25), 0 4px 28px rgba(220,184,92,.62); filter: brightness(1.08); }
    }
    a.btn:focus-visible,
    .wordmark:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    a.btn.primary:focus-visible { outline-color: var(--text); }

    @media (max-width: 599.98px){
      .top { padding: 16px 16px 0; }
      .wordmark { gap: 8px; font-size: 14px; }
      .wordmark img { height: 24px; }
      .wordmark span { padding-left: 8px; }
      .center { align-items: flex-start; padding: 24px 16px 32px; }
      .wrap { padding: 24px 20px; }
      h1 { font-size: 28px; line-height: 32px; }
      .actions { flex-direction: column; }
    }
    @media (prefers-reduced-motion: reduce){
      a.btn.primary.pulse { animation: none; }
      a.btn { transition: none; }
    }
  </style>
  <!-- Google tag (gtag.js): Google Ads conversion measurement. Settings live in assets/ads-tag.js -->
  <script async src="https://www.googletagmanager.com/gtag/js?id=AW-16753267045"></script>
  <script src="/assets/ads-tag.js"></script>
<?php if ($success): ?>
  <!-- Google Ads conversion "Office Hours - Question submitted". Only on a stored upload. -->
  <script>
    gtag('event', 'conversion', {
      'send_to': 'AW-16753267045/tdZDCLDw_s0dEOWiyrQ-'<?php if ($conversionId !== ''): ?>,
      'transaction_id': '<?php echo $conversionId; ?>'<?php endif; ?>

    });
  </script>
<?php endif; ?>
</head>
<body>
  <div class="top">
    <a class="wordmark" href="index.html"><img src="assets/actual-logo-white.webp" alt="Actual" width="118" height="28"><span>Office Hours</span></a>
  </div>
  <div class="center">
  <div class="wrap">
    <?php if ($success): ?>
      <div class="badge ok" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></div>
      <?php if ($queuePosition > 0): ?>
        <h1>You're <span class="pos">#<?php echo $queuePosition; ?></span> in the queue</h1>
        <p class="lead">Thanks! Your screenshot was received.</p>
      <?php else: ?>
        <h1>Thanks! Your screenshot was received.</h1>
        <p class="lead"><?php echo h($msg); ?></p>
      <?php endif; ?>
      <p>Tip: Click <strong>View queue</strong> and upvote your own question to boost your chances of getting picked live.</p>
      <p>Check our Discord to download a copy of the solution after the stream!</p>
    <?php else: ?>
      <div class="badge" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></div>
      <h1>Upload failed</h1>
      <p class="lead"><?php echo h($msg); ?></p>
    <?php endif; ?>
    <div class="actions">
    <?php if ($success): ?>
      <a class="btn primary pulse" href="stats.php">View queue</a>
      <a class="btn discord" href="https://discord.actual.education" target="_blank" rel="noopener noreferrer">Discord</a>
      <a class="btn again" href="index.html">Submit another</a>
    <?php else: ?>
      <a class="btn primary" href="index.html">Try again</a>
      <a class="btn queue" href="stats.php">View queue</a>
      <a class="btn discord" href="https://discord.actual.education" target="_blank" rel="noopener noreferrer">Discord</a>
    <?php endif; ?>
    </div>
  </div>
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
