<?php
header('X-Content-Type-Options: nosniff');
$build_version = '2026-12-03.01';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Office Hours Submissions Queue</title>
<link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png">
<link rel="icon" type="image/png" sizes="192x192" href="assets/favicon-192.png">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<style>
  /* ===== Tokens (shared with the submit page) ===== */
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

    /* One accent: the gold of the Actual cap */
    --accent:      #dcb85c;
    --accent-soft: rgba(220,184,92,.10);
    --accent-line: rgba(220,184,92,.45);

    /* Green only means "live" */
    --live: #42c17b;

    --ease: cubic-bezier(.22,1,.36,1);
    --sans: "Helvetica Neue", Helvetica, Arial, "Liberation Sans", sans-serif;

    --header-h: 64px;
  }

  *, *::before, *::after { box-sizing: border-box; }
  html, body { height: 100%; }
  html { -webkit-text-size-adjust: 100%; }
  body{
    margin: 0;
    background: var(--bg);
    color: var(--text);
    font-family: var(--sans);
    font-size: 16px;
    line-height: 24px;
    -webkit-font-smoothing: antialiased;
  }

  /* ===== Top bar ===== */
  .header{
    position: fixed; top: 0; left: 0; right: 0;
    height: var(--header-h);
    z-index: 10;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 0 24px;
    background: var(--bg);
    border-bottom: 1px solid var(--line);
  }
  .wordmark{
    display: flex;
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
  .wordmark:focus-visible { outline: 2px solid var(--accent); outline-offset: 4px; }

  .count-wrap{
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--text-2);
    font-size: 14px;
    line-height: 20px;
  }
  /* The page polls every few seconds, so the dot is honest */
  .count-wrap::before{
    content: "";
    flex: none;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--live);
    animation: live 2.4s ease-in-out infinite;
  }
  @keyframes live { 50% { opacity: .35; } }
  .count{
    min-width: 2ch;
    color: var(--accent);
    font-size: 28px;
    line-height: 32px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    text-align: right;
  }

  /* ===== Page ===== */
  .page{
    display: flex;
    justify-content: center;
    padding: calc(var(--header-h) + 32px) 24px 48px;
  }
  .wrap { width: 100%; max-width: 980px; }

  h1{
    margin: 0 0 8px;
    font-size: 32px;
    line-height: 36px;
    font-weight: 700;
    letter-spacing: -.01em;
  }
  .sub{
    max-width: 44rem;
    margin: 0 0 24px;
    color: var(--text-2);
    font-size: 15px;
    line-height: 24px;
  }

  /* ===== Queue rows ===== */
  .board { display: flex; flex-direction: column; gap: 8px; }
  .row{
    position: relative;
    overflow: hidden;
    padding: 12px 16px;
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 12px;
  }
  /* The question being worked on right now: a gold border that glows and pulses.
     The board is redrawn every 3 seconds, which restarts the animation, so the
     cycle is 1.5s: the restart lands where the glow is at its dimmest. */
  .row:has(.star){
    border-color: var(--accent);
    box-shadow: 0 0 0 1px rgba(220,184,92,.30), 0 0 12px rgba(220,184,92,.25);
    animation: winnerGlow 1.5s ease-in-out infinite;
  }
  @keyframes winnerGlow {
    0%, 100% { box-shadow: 0 0 0 1px rgba(220,184,92,.30), 0 0 12px rgba(220,184,92,.25); }
    50%      { box-shadow: 0 0 0 1px rgba(220,184,92,.65), 0 0 28px rgba(220,184,92,.55); }
  }
  .row:has(.star) a.name-link { color: var(--accent); }

  /* Share of the vote, as a bar of brushed gold behind the row.
     It is see-through gold over the navy card, so light text stays readable:
     the bright band is kept to the top 10px, inside the row's padding. */
  .vote-bar{
    position: absolute; left: 0; top: 0; bottom: 0;
    background:
      linear-gradient(100deg, transparent 30%, rgba(255,248,214,.12) 44%, transparent 58%),
      linear-gradient(to bottom,
        rgba(255,236,170,.46) 0,
        rgba(226,190,98,.44) 10px,
        rgba(168,132,52,.44) 55%,
        rgba(140,108,38,.46) calc(55% + 1px),
        rgba(214,176,84,.40) 100%);
    /* a polished top edge, and a solid gold line marking where the share ends */
    box-shadow: inset 0 1px 0 rgba(255,244,200,.55), inset -2px 0 0 #f0d688;
    pointer-events: none;
  }
  .row-inner{
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    /* a hairline of shadow keeps letters crisp where they cross the gold */
    text-shadow: 0 1px 1px rgba(5,8,16,.6);
  }

  .name{
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 4px 8px;
    min-width: 0;
    font-weight: 600;
  }
  a.name-link{
    color: inherit;
    text-decoration: none;
    overflow-wrap: anywhere;
    border-radius: 4px;
  }
  a.name-link:hover { text-decoration: underline; text-underline-offset: 3px; }
  a.name-link:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

  /* The script prints a star emoji for the winner; draw a line icon instead */
  .name .star{
    flex: none;
    width: 18px;
    height: 18px;
    font-size: 0;
    background: var(--accent);
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z'/%3E%3C/svg%3E") center / contain no-repeat;
            mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z'/%3E%3C/svg%3E") center / contain no-repeat;
  }

  .posted-wrap { display: inline-flex; align-items: center; flex-wrap: wrap; gap: 4px 8px; }
  .posted { color: #cfd8ee; font-size: 13px; line-height: 20px; font-weight: 400; }

  /* Tags: time in queue, subject, difficulty */
  .queue-minutes,
  .classification-pill{
    display: inline-block;
    padding: 2px 8px;
    border: 1px solid var(--line-strong);
    border-radius: 6px;
    font-size: 12px;
    line-height: 16px;
    font-weight: 500;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }
  .queue-minutes { background: var(--raised); color: var(--text); }
  .classification-pill { background: var(--card); color: var(--text); }
  /* Difficulty keeps its green-to-red colour, set inline by the script */
  .difficulty-pill { border-color: transparent; color: #07120c; font-weight: 600; text-shadow: none; }

  .meta{
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--text);
    font-size: 13px;
    line-height: 20px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }
  .meta > span:first-child { margin-right: 4px; }

  .upvote-btn,
  .classify-btn{
    height: 32px;
    padding: 0 12px;
    border-radius: 8px;
    font: inherit;
    font-size: 13px;
    line-height: 20px;
    font-weight: 500;
    cursor: pointer;
    transition: background-color .15s var(--ease), border-color .15s var(--ease), color .15s var(--ease);
  }
  .upvote-btn{
    min-width: 88px;
    background: var(--raised);
    border: 1px solid var(--line-strong);
    color: var(--text);
    font-variant-numeric: tabular-nums;
  }
  .upvote-btn:hover:not([disabled]) { border-color: var(--accent); color: var(--accent); }
  .upvote-btn:active:not([disabled]) { transform: scale(.98); }
  .classify-btn{
    background: var(--card);
    border: 1px solid var(--line-strong);
    color: var(--text-2);
  }
  .classify-btn:hover:not([disabled]) { background: var(--raised); color: var(--text); }
  .upvote-btn:focus-visible,
  .classify-btn:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
  .upvote-btn[disabled],
  .classify-btn[disabled] { opacity: .5; cursor: default; }
  .upvote-btn[data-winner="1"]{
    opacity: 1;
    background: transparent;
    border-color: transparent;
    color: var(--accent);
  }

  .winner-worked{
    color: var(--accent);
    font-size: 13px;
    line-height: 20px;
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .empty{
    padding: 32px 16px;
    border: 1px solid var(--line);
    border-radius: 12px;
    color: var(--text-2);
    text-align: center;
  }

  .footer-meta{
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 16px;
  }
  .updated-at,
  .build-version{
    color: var(--text-3);
    font-size: 12px;
    line-height: 16px;
    font-variant-numeric: tabular-nums;
  }
  .build-version { text-align: right; }

  /* ===== Classification panel ===== */
  .classification-pop{
    position: fixed;
    left: 50%;
    bottom: 24px;
    transform: translateX(-50%);
    display: none;
    z-index: 30;
    width: min(400px, calc(100vw - 32px));
    max-height: calc(100vh - 48px);
    overflow-y: auto;
    padding: 16px;
    background: var(--raised);
    border: 1px solid var(--line-strong);
    border-radius: 12px;
    box-shadow: 0 12px 32px rgba(0,0,0,.4);
  }
  .classification-pop.is-open { display: block; }
  .classification-pop-head{
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
    font-size: 15px;
    line-height: 20px;
    font-weight: 600;
  }
  .classification-pop-close{
    width: 32px;
    height: 32px;
    margin: -8px -8px -8px 0;
    border: 0;
    border-radius: 8px;
    background: transparent;
    color: var(--text-2);
    font-size: 20px;
    line-height: 1;
    cursor: pointer;
    transition: background-color .15s var(--ease), color .15s var(--ease);
  }
  .classification-pop-close:hover { background: var(--raised-hover); color: var(--text); }
  .classification-pop-close:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
  /* Thumbnail of the submitted screenshot; click to open it full size */
  .classification-thumb{
    display: block;
    margin-bottom: 12px;
    border: 1px solid var(--line-strong);
    border-radius: 8px;
    overflow: hidden;
    background: var(--bg);
    color: var(--text-2);
    font-size: 12px;
    line-height: 16px;
    text-align: center;
    text-decoration: none;
    transition: border-color .15s var(--ease), color .15s var(--ease);
  }
  .classification-thumb[hidden] { display: none; }
  .classification-thumb img{
    display: block;
    width: 100%;
    height: 176px;
    object-fit: contain;
  }
  .classification-thumb span{
    display: block;
    padding: 8px;
    border-top: 1px solid var(--line);
  }
  .classification-thumb:hover { border-color: var(--accent); color: var(--accent); }
  .classification-thumb:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }

  .classification-grid{
    display: grid;
    grid-template-columns: minmax(128px, 176px) 1fr;
    gap: 8px 12px;
    color: var(--text-2);
    font-size: 13px;
    line-height: 20px;
  }
  .classification-grid dt { margin: 0; }
  .classification-grid dd { margin: 0; color: var(--text); overflow-wrap: anywhere; }

  /* ===== Spin wheel ===== */
  .wheel-overlay{
    position: fixed; inset: 0;
    display: none;
    align-items: center;
    justify-content: center;
    background: rgba(5,8,16,.84);
    z-index: 50;
  }
  .wheel-shell { position: relative; width: min(540px, 92vw); }
  #wheelCanvas { display: block; width: 100%; height: auto; }
  .wheel-pointer{
    position: absolute;
    top: -6px;
    left: 50%;
    transform: translateX(-50%);
    width: 0; height: 0;
    border-left: 14px solid transparent;
    border-right: 14px solid transparent;
    border-top: 24px solid var(--text);
    filter: drop-shadow(0 2px 2px rgba(0,0,0,.45));
  }
  .wheel-status{
    min-height: 28px;
    margin-top: 16px;
    color: var(--text);
    font-size: 18px;
    line-height: 28px;
    font-weight: 600;
    text-align: center;
  }

  /* ===== Phones ===== */
  @media (max-width: 640px){
    .header { padding: 0 16px; }
    .wordmark { gap: 8px; font-size: 14px; }
    .wordmark img { height: 24px; }
    .wordmark span { padding-left: 8px; }
    .count { font-size: 24px; line-height: 28px; }

    .page { padding: calc(var(--header-h) + 24px) 16px 32px; }
    h1 { font-size: 24px; line-height: 28px; letter-spacing: 0; }
    .sub { margin-bottom: 16px; font-size: 14px; line-height: 20px; }

    .row { padding: 12px; }
    .row-inner { flex-direction: column; align-items: flex-start; gap: 8px; }
    .meta { flex-wrap: wrap; white-space: normal; }
    .meta > span:first-child { flex-basis: 100%; margin-right: 0; }
  }

  @media (prefers-reduced-motion: reduce){
    .count-wrap::before,
    .row:has(.star) { animation: none; }
    .upvote-btn, .classify-btn, .classification-pop-close { transition: none; }
  }
</style>
  <!-- Google tag (gtag.js): Google Ads conversion measurement. Settings live in assets/ads-tag.js -->
  <script async src="https://www.googletagmanager.com/gtag/js?id=AW-16753267045"></script>
  <script src="/assets/ads-tag.js"></script>
</head>
<body>
  <header class="header" role="banner" aria-live="polite">
    <a class="wordmark" href="./"><img src="assets/actual-logo-white.webp" alt="Actual" width="118" height="28"><span>Office Hours</span></a>
    <div class="count-wrap">
      <span>In queue</span>
      <span class="count" id="count">0</span>
    </div>
  </header>

  <main class="page" role="main">
    <section class="wrap">
      <h1>Office Hours queue</h1>
      <p class="sub">Upvote your question every 3 minutes to boost your chances. The longer it waits, the better its odds of getting picked. Click any username to see what was submitted.</p>
      <div class="board" id="board" aria-live="polite"></div>
      <div class="footer-meta">
        <div class="updated-at" id="updated">Updated --</div>
        <div class="build-version">build <?php echo htmlspecialchars($build_version); ?></div>
      </div>
    </section>
  </main>

  <div class="wheel-overlay" id="wheelOverlay" aria-hidden="true">
    <div class="wheel-shell">
      <div class="wheel-pointer"></div>
      <canvas id="wheelCanvas" width="520" height="520"></canvas>
      <div class="wheel-status" id="wheelStatus"></div>
    </div>
  </div>

  <div class="classification-pop" id="classificationPop" aria-live="polite">
    <div class="classification-pop-head">
      <span>Classification</span>
      <button class="classification-pop-close" id="classificationPopClose" type="button" aria-label="Close classification">&times;</button>
    </div>
    <a class="classification-thumb" id="classificationThumbLink" target="_blank" rel="noopener noreferrer" hidden>
      <img id="classificationThumb" alt="Submitted screenshot">
      <span>Open full image</span>
    </a>
    <div id="classificationBody" class="classification-grid"></div>
  </div>

<script>
function toUrl(p){
  if(!p) return '#';
  p = String(p).replace(/\\/g, '/');
  try { if (new URL(p).protocol.indexOf('http') === 0) return p; } catch(e){}

  // Build app-relative URLs from wherever stats.php is hosted.
  var dir = '/';
  var pathname = window.location.pathname || '/';
  var slashIdx = pathname.lastIndexOf('/');
  if (slashIdx >= 0) dir = pathname.slice(0, slashIdx + 1);

  if (p.charAt(0) === '/') return p;

  var needle = '/public_html/';
  var idx = p.indexOf(needle);
  if (idx !== -1){
    var rel = p.slice(idx + needle.length).replace(/^\/+/, '');
    return '/' + rel;
  }

  var uploadIdx = p.indexOf('/uploadedImages/');
  if (uploadIdx !== -1) {
    var relUpload = p.slice(uploadIdx + 1);
    return '/' + relUpload;
  }

  if (p.indexOf('uploadedImages/') === 0) {
    return dir + p.replace(/^\/+/, '');
  }

  var base = p.split('/').pop();
  return dir + 'uploadedImages/' + encodeURIComponent(base);
}

function growthVotesAt(tsUnix, atUnix){
  if (!(tsUnix > 0) || !(atUnix > tsUnix)) return 0;
  var ageMin = (atUnix - tsUnix) / 60;
  if (ageMin <= 45) return ageMin * 2;
  if (ageMin <= 90) return 90 + ((ageMin - 45) * 4);
  return 270 + ((ageMin - 90) * 6);
}

function computeVotes(entry){
  if (entry && entry.winner) return 0;
  var now = nowUnix();
  var tsUnix = entry && entry.ts ? parseInt(entry.ts, 10) : 0;
  var updatedTs = entry && entry.vote_growth_updated_ts ? parseInt(entry.vote_growth_updated_ts, 10) : tsUnix;
  if (!(updatedTs >= tsUnix)) updatedTs = tsUnix;
  if (updatedTs > now) updatedTs = now;
  var divisor = entry && entry.vote_share_divisor ? parseInt(entry.vote_share_divisor, 10) : 1;
  if (!(divisor >= 1)) divisor = 1;
  var accrued = entry && entry.vote_growth_accrued != null ? parseFloat(entry.vote_growth_accrued) : 0;
  if (!(accrued >= 0)) accrued = 0;
  if (now > updatedTs) {
    accrued += (growthVotesAt(tsUnix, now) - growthVotesAt(tsUnix, updatedTs)) / divisor;
  }
  var baseStart = entry && entry.vote_base_votes != null ? parseInt(entry.vote_base_votes, 10) : 10;
  if (!(baseStart >= 0)) baseStart = 10;
  var baseVotes = baseStart + Math.floor(accrued);
  var upvotes = entry && entry.upvotes ? parseInt(entry.upvotes, 10) : 0;
  var weightedVotes = !(upvotes > 0) ? baseVotes : Math.floor(baseVotes * (1 + Math.log(upvotes + 1)));
  return Math.max(0, Math.floor(weightedVotes * classificationPriorityMultiplier(entry)));
}

function growthRatePerHour(entry){
  if (entry && entry.winner) return 0;
  var now = nowUnix();
  var tsUnix = entry && entry.ts ? parseInt(entry.ts, 10) : 0;
  if (!(tsUnix > 0) || !(now > tsUnix)) return 0;
  var ageMin = (now - tsUnix) / 60;
  var hourly = 0;
  if (ageMin <= 45) hourly = 120;
  else if (ageMin <= 90) hourly = 240;
  else hourly = 360;
  var divisor = entry && entry.vote_share_divisor ? parseInt(entry.vote_share_divisor, 10) : 1;
  if (!(divisor >= 1)) divisor = 1;
  return (hourly / divisor) * classificationPriorityMultiplier(entry);
}

function classificationPriorityMultiplier(entry){
  var classification = entry && (entry.homework_classification || entry.homework_classification_public);
  if (!classification || typeof classification !== 'object') return 1;
  if (entry && (entry.classification_default_rate || entry.homework_classification_default_rate)) return 1;
  if (classificationHasUnreadableProblemText(classification)) return 1;

  var timeMultiplier = 1;
  var gradeMultiplier = 1;
  var minutes = classification.estimated_time_minutes != null ? parseFloat(classification.estimated_time_minutes) : NaN;
  if (!isNaN(minutes)) {
    if (minutes <= 5) timeMultiplier = 1.6;
    else if (minutes < 10) timeMultiplier = 1.3;
    else if (minutes <= 15) timeMultiplier = 1;
    else if (minutes <= 25) timeMultiplier = 0.65;
    else timeMultiplier = 0.4;
  }

  var grade = classification.estimated_grade_level != null ? parseInt(classification.estimated_grade_level, 10) : NaN;
  if (!isNaN(grade)) {
    if (grade < 10) gradeMultiplier = 1.35;
    else if (grade <= 12) gradeMultiplier = 1;
    else if (grade <= 14) gradeMultiplier = 0.6;
    else gradeMultiplier = 0.45;
  }

  var multiplier = timeMultiplier * gradeMultiplier;
  if (multiplier < 0.25) multiplier = 0.25;
  if (multiplier > 2.5) multiplier = 2.5;
  return multiplier;
}

function classificationHasUnreadableProblemText(classification){
  if (!classification || typeof classification !== 'object' || !Object.prototype.hasOwnProperty.call(classification, 'extracted_problem_text')) return false;
  var text = (classification.extracted_problem_text == null ? '' : String(classification.extracted_problem_text)).replace(/\s+/g, ' ').trim();
  var normalized = text.toLowerCase();
  var compact = text.replace(/[^a-z0-9]/gi, '');
  if (!text || compact.length < 3) return true;
  var phrases = ['no readable problem text', 'no readable text', 'unreadable', 'blank image', 'blank screenshot', 'no problem text', 'cannot read', 'unable to read'];
  if (normalized.length <= 100) {
    for (var i=0; i<phrases.length; i++) {
      if (normalized.indexOf(phrases[i]) !== -1) return true;
    }
  }
  var confidence = classification.confidence != null ? parseFloat(classification.confidence) : 1;
  return !!classification.needs_human_review && confidence <= 0.25 && compact.length < 12;
}

function formatPostedTime(tsUnix){
  if (!tsUnix) return '';
  return new Date(tsUnix * 1000).toLocaleTimeString();
}

function formatQueueMinutes(tsUnix){
  if (!tsUnix) return '';
  var mins = Math.max(0, Math.floor((nowUnix() - tsUnix) / 60));
  return mins + ' min ago';
}

function safeText(v){ return (v == null ? '' : String(v)).replace(/[<>]/g,''); }

function safeAttr(v){
  return safeText(v).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function aboutClassificationForDisplay(raw){
  if (!raw || typeof raw !== 'object') return null;
  var out = {};
  var keys = [
    'detected_subject',
    'topic',
    'subtopic',
    'difficulty_1_to_10',
    'estimated_time_minutes',
    'estimated_grade_level',
    'question_type',
    'confidence',
    'reason_for_rating'
  ];
  for (var i=0; i<keys.length; i++) {
    var key = keys[i];
    if (Object.prototype.hasOwnProperty.call(raw, key)) out[key] = raw[key];
  }
  return Object.keys(out).length ? out : null;
}

var lastSpinTs = 0;
var spinReady = false;
var isSpinning = false;
var currentEntries = [];
var upvoteBusy = false;
var serverOffsetSec = 0;
var queueFetchInFlight = false;
var spinFetchInFlight = false;
var tickInFlight = false;

function syncServerTimeFromResponse(res){
  if (!res || !res.headers) return;
  var raw = res.headers.get('X-Server-Time');
  var serverTs = raw ? parseInt(raw, 10) : 0;
  if (serverTs > 0) {
    serverOffsetSec = serverTs - (Date.now() / 1000);
  }
}

function nowUnix(){
  return (Date.now() / 1000) + serverOffsetSec;
}

async function fetchJson(url, options, timeoutMs){
  var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  var timeout = null;
  var opts = options || {};
  if (controller) {
    opts.signal = controller.signal;
    timeout = setTimeout(function(){ controller.abort(); }, timeoutMs || 8000);
  }
  try {
    var res = await fetch(url, opts);
    syncServerTimeFromResponse(res);
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return await res.json();
  } finally {
    if (timeout) clearTimeout(timeout);
  }
}

function formatCooldown(seconds){
  var s = Math.max(0, seconds || 0);
  var m = Math.floor(s / 60);
  var r = s % 60;
  return m + ':' + (r < 10 ? '0' : '') + r;
}

function formatElapsed(seconds){
  var s = Math.max(0, seconds || 0);
  var h = Math.floor(s / 3600);
  var m = Math.floor((s % 3600) / 60);
  var r = s % 60;
  function pad(n){ return n < 10 ? ('0' + n) : String(n); }
  if (h > 0) return h + ':' + pad(m) + ':' + pad(r);
  return m + ':' + pad(r);
}

function refreshUpvoteButtons(){
  var now = Math.floor(nowUnix());
  var buttons = document.querySelectorAll('.upvote-btn');
  for (var i=0; i<buttons.length; i++) {
    var btn = buttons[i];
    var isWinner = btn.getAttribute('data-winner') === '1';
    var until = parseInt(btn.getAttribute('data-cooldown-until') || '0', 10);
    var cooldown = Math.max(0, until - now);
    var disabled = upvoteBusy || isSpinning || isWinner || cooldown > 0;
    btn.disabled = disabled;
    if (isWinner) {
      btn.textContent = 'Winner';
    } else if (cooldown > 0) {
      btn.textContent = 'Wait ' + formatCooldown(cooldown);
    } else {
      btn.textContent = 'Upvote';
    }
  }

  var worked = document.querySelectorAll('.winner-worked[data-winner-since]');
  for (var j=0; j<worked.length; j++) {
    var el = worked[j];
    var since = parseInt(el.getAttribute('data-winner-since') || '0', 10);
    if (since > 0) {
      var elapsed = now - since;
      if (elapsed < 0) elapsed = 0;
      el.textContent = 'Working: ' + formatElapsed(elapsed);
    }
  }
}

function rankedEntries(rawEntries){
  var entries = Array.isArray(rawEntries) ? rawEntries : [];
  var voteTotal = 0;
  for (var i=0; i<entries.length; i++) voteTotal += computeVotes(entries[i]);

  var mapped = [];
  for (var j=0; j<entries.length; j++) {
    var e = entries[j] || {};
    var v = computeVotes(e);
    var winnerSince = 0;
    if (e.winner) {
      var wts = e.winner_ts ? parseInt(e.winner_ts, 10) : 0;
      var sts = lastSpinTs ? parseInt(lastSpinTs, 10) : 0;
      winnerSince = wts > 0 ? wts : sts;
      if (sts > winnerSince) winnerSince = sts;
    }
    mapped.push({
      username: safeText(e.username || 'Anonymous'),
      path: e.path || '',
      ts: e.ts || 0,
      winner: !!e.winner,
      winnerTs: winnerSince,
      upvotes: e.upvotes ? parseInt(e.upvotes, 10) : 0,
      entryKey: e.entry_key || '',
      upvoteCooldownUntil: e.upvote_cooldown_until ? parseInt(e.upvote_cooldown_until, 10) : 0,
      classificationSubject: safeText(e.classification_subject || ''),
      classificationDifficulty: e.classification_difficulty ? parseInt(e.classification_difficulty, 10) : 0,
      classificationAbout: aboutClassificationForDisplay(e.homework_classification_public),
      votes: v,
      votesPerHour: growthRatePerHour(e),
      odds: voteTotal > 0 ? (v * 100 / voteTotal) : 0
    });
  }

  mapped.sort(function(a, b){
    if (a.winner && !b.winner) return -1;
    if (!a.winner && b.winner) return 1;
    if (b.votes !== a.votes) return b.votes - a.votes;
    return (a.ts || 0) - (b.ts || 0);
  });

  return { entries: mapped, totalVotes: voteTotal };
}

function renderBoard(rawEntries){
  currentEntries = Array.isArray(rawEntries) ? rawEntries : [];
  var board = document.getElementById('board');
  var countEl = document.getElementById('count');
  var updatedEl = document.getElementById('updated');
  var rank = rankedEntries(currentEntries);

  countEl.textContent = rank.entries.length.toLocaleString();
  updatedEl.textContent = 'Updated ' + new Date().toLocaleTimeString();

  if (rank.entries.length === 0) {
    board.innerHTML = '<div class="empty">No submissions yet.</div>';
    return;
  }

  var html = '';
  for (var i=0; i<rank.entries.length; i++) {
    var e = rank.entries[i];
    var width = rank.totalVotes > 0 ? (e.votes * 100 / rank.totalVotes) : 0;
    var href = toUrl(e.path);
    var star = e.winner ? '<span class="star">&#11088;</span>' : '';
    var posted = formatPostedTime(e.ts);
    var queueMins = formatQueueMinutes(e.ts);
    var postedMeta = '';
    var classButton = '';
    var subjectPill = e.classificationSubject ? '<span class="classification-pill">' + safeText(e.classificationSubject) + '</span>' : '';
    var difficultyPill = '';
    if (e.classificationDifficulty) {
      var difficultyHue = Math.max(0, Math.min(120, 120 - ((e.classificationDifficulty - 1) * (120 / 9))));
      difficultyPill = '<span class="classification-pill difficulty-pill" style="background:linear-gradient(180deg, hsl(' + difficultyHue.toFixed(0) + ', 78%, 62%), hsl(' + difficultyHue.toFixed(0) + ', 72%, 49%));">Difficulty ' + e.classificationDifficulty + '/10</span>';
    }
    if (posted || queueMins) {
      postedMeta = '<span class="posted-wrap">' +
        (posted ? '<span class="posted">Submitted ' + posted + '</span>' : '') +
        (queueMins ? '<span class="queue-minutes">' + queueMins + '</span>' : '') +
        subjectPill +
        difficultyPill +
      '</span>';
    }
    if (e.classificationAbout) {
      classButton = '<button class="classify-btn" type="button" data-about="' + safeAttr(JSON.stringify(e.classificationAbout)) + '">About</button>';
    } else {
      classButton = '<button class="classify-btn" type="button" disabled>About</button>';
    }
    html += '' +
      '<div class="row">' +
        '<div class="vote-bar" style="width:' + width.toFixed(2) + '%"></div>' +
        '<div class="row-inner">' +
          '<div class="name">' + star + '<a class="name-link" href="' + href + '" target="_blank" rel="noopener noreferrer">' + e.username + '</a>' + postedMeta + '</div>' +
          '<div class="meta"><span>' + e.votes + ' votes | ' + e.upvotes + ' supers | ' + e.odds.toFixed(1) + '% | +' + e.votesPerHour.toFixed(0) + '/hr</span>' + classButton + '<button class="upvote-btn" data-entry-key="' + e.entryKey + '" data-winner="' + (e.winner ? '1' : '0') + '" data-cooldown-until="' + (e.upvoteCooldownUntil || 0) + '">Upvote</button>' + (e.winner ? '<span class="winner-worked" data-winner-since="' + (e.winnerTs || 0) + '"></span>' : '') + '</div>' +
        '</div>' +
      '</div>';
  }
  board.innerHTML = html;
  refreshUpvoteButtons();
}

function drawWheel(ctx, wheelEntries, angle, highlightIndex){
  var w = ctx.canvas.width;
  var h = ctx.canvas.height;
  var cx = w / 2;
  var cy = h / 2;
  var r = Math.min(w, h) * 0.45;
  var total = 0;
  var i;
  var colors = ['#4cc9f0','#4895ef','#4361ee','#3a0ca3','#2a9d8f','#f4a261','#e76f51','#f94144','#90be6d','#577590','#f8961e','#43aa8b'];

  for (i=0; i<wheelEntries.length; i++) total += wheelEntries[i].votes;
  if (total <= 0) return;

  ctx.clearRect(0, 0, w, h);
  ctx.save();
  ctx.translate(cx, cy);

  var cursor = 0;
  for (i=0; i<wheelEntries.length; i++) {
    var frac = wheelEntries[i].votes / total;
    var arc = frac * Math.PI * 2;
    var start = angle + cursor - Math.PI / 2;
    var end = start + arc;

    ctx.beginPath();
    ctx.moveTo(0, 0);
    ctx.arc(0, 0, r, start, end, false);
    ctx.closePath();
    ctx.fillStyle = (i === highlightIndex) ? '#f9c74f' : colors[i % colors.length];
    ctx.fill();

    ctx.lineWidth = 1.5;
    ctx.strokeStyle = 'rgba(255,255,255,0.3)';
    ctx.stroke();

    if (arc > 0.22) {
      var mid = start + arc / 2;
      var tx = Math.cos(mid) * r * 0.67;
      var ty = Math.sin(mid) * r * 0.67;
      var label = safeText(wheelEntries[i].username || 'Anonymous');
      if (label.length > 14) label = label.slice(0, 14) + '...';
      ctx.save();
      ctx.translate(tx, ty);
      ctx.rotate(mid + Math.PI / 2);
      ctx.fillStyle = 'rgba(255,255,255,0.95)';
      ctx.font = 'bold 13px system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif';
      ctx.textAlign = 'center';
      ctx.fillText(label, 0, 0);
      ctx.restore();
    }

    cursor += arc;
  }

  ctx.beginPath();
  ctx.arc(0, 0, r * 0.13, 0, Math.PI * 2, false);
  ctx.fillStyle = '#fff';
  ctx.fill();
  ctx.restore();
}

function playSpin(spinData){
  if (!spinData || !Array.isArray(spinData.entries) || spinData.entries.length === 0) return;
  isSpinning = true;

  var overlay = document.getElementById('wheelOverlay');
  var statusEl = document.getElementById('wheelStatus');
  var canvas = document.getElementById('wheelCanvas');
  var ctx = canvas.getContext('2d');
  var wheelEntries = [];

  for (var i=0; i<spinData.entries.length; i++) {
    var se = spinData.entries[i] || {};
    var v = parseInt(se.votes, 10);
    if (v < 1) v = 1;
    wheelEntries.push({
      username: safeText(se.username || 'Anonymous'),
      votes: v
    });
  }

  var winnerIndex = parseInt(spinData.winner_index, 10);
  if (!(winnerIndex >= 0 && winnerIndex < wheelEntries.length)) {
    winnerIndex = -1;
    var wu = safeText(spinData.winner_username || '');
    for (i=0; i<wheelEntries.length; i++) {
      if (wheelEntries[i].username === wu) { winnerIndex = i; break; }
    }
  }
  if (winnerIndex < 0) winnerIndex = 0;

  var total = 0;
  for (i=0; i<wheelEntries.length; i++) total += wheelEntries[i].votes;
  var running = 0;
  for (i=0; i<winnerIndex; i++) running += wheelEntries[i].votes;
  var winnerFracStart = total > 0 ? running / total : 0;
  var winnerFracMid = winnerFracStart + (wheelEntries[winnerIndex].votes / total) / 2;
  var tau = Math.PI * 2;
  var target = ((-winnerFracMid * tau) % tau + tau) % tau;
  var turns = 8 + Math.floor(Math.random() * 3);
  var finalAngle = turns * tau + target;

  overlay.style.display = 'flex';
  overlay.setAttribute('aria-hidden', 'false');
  statusEl.textContent = 'Preparing spin...';

  var start = null;
  var duration = 8000;
  var startAngle = 0;

  function easeOutCubic(t){ return 1 - Math.pow(1 - t, 3); }

  function frame(ts){
    if (!start) start = ts;
    var p = (ts - start) / duration;
    if (p > 1) p = 1;
    var eased = easeOutCubic(p);
    var ang = startAngle + (finalAngle - startAngle) * eased;
    drawWheel(ctx, wheelEntries, ang, p >= 1 ? winnerIndex : -1);
    if (p < 1) {
      requestAnimationFrame(frame);
    } else {
      var winnerName = wheelEntries[winnerIndex] ? wheelEntries[winnerIndex].username : 'Winner';
      statusEl.textContent = 'Winner: ' + winnerName;
      setTimeout(function(){
        overlay.style.display = 'none';
        overlay.setAttribute('aria-hidden', 'true');
        isSpinning = false;
        fetchQueue();
        refreshUpvoteButtons();
      }, 1300);
    }
  }

  drawWheel(ctx, wheelEntries, 0, -1);
  setTimeout(function(){
    statusEl.textContent = 'Spinning...';
    requestAnimationFrame(frame);
  }, 2000);
}

async function fetchQueue(){
  if (isSpinning || queueFetchInFlight) return;
  queueFetchInFlight = true;
  try {
    var data = await fetchJson('queue.php', { cache: 'no-store' }, 7000);
    renderBoard(Array.isArray(data) ? data : []);
  } catch (err) {
    console.error(err);
  } finally {
    queueFetchInFlight = false;
  }
}

async function submitUpvote(entryKey){
  if (!entryKey || upvoteBusy || isSpinning) return;
  upvoteBusy = true;
  refreshUpvoteButtons();
  try {
    var res = await fetch('queue.php?upvote=1', {
      method: 'POST',
      cache: 'no-store',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ entry_key: entryKey })
    });
    syncServerTimeFromResponse(res);
    var payload = await res.json();
    if (payload && payload.ok) {
      await fetchQueue();
    } else if (payload && payload.cooldown_remaining) {
      await fetchQueue();
    }
  } catch (err) {
    console.error(err);
  }
  upvoteBusy = false;
  refreshUpvoteButtons();
}

document.addEventListener('click', function(evt){
  var target = evt.target;
  if (!target || !target.classList) return;

  if (target.id === 'classificationPopClose') {
    var closePop = document.getElementById('classificationPop');
    if (closePop) closePop.classList.remove('is-open');
    return;
  }

  if (target.classList.contains('classify-btn') && !target.disabled) {
    var pop = document.getElementById('classificationPop');
    var bodyEl = document.getElementById('classificationBody');
    if (!pop || !bodyEl) return;
    var about = null;
    try { about = JSON.parse(target.getAttribute('data-about') || '{}'); } catch (_e) { about = null; }
    var keys = [
      'detected_subject',
      'topic',
      'subtopic',
      'difficulty_1_to_10',
      'estimated_time_minutes',
      'estimated_grade_level',
      'question_type',
      'confidence',
      'reason_for_rating'
    ];
    var html = '';
    function label(key){ return String(key).replace(/_/g, ' ').replace(/\b\w/g, function(ch){ return ch.toUpperCase(); }); }
    for (var i=0; i<keys.length; i++) {
      var key = keys[i];
      if (!about || !Object.prototype.hasOwnProperty.call(about, key)) continue;
      html += '<dt>' + safeText(label(key)) + '</dt><dd>' + safeText(about[key]) + '</dd>';
    }
    bodyEl.innerHTML = html || '<dt>Status</dt><dd>Unavailable</dd>';

    // Thumbnail of the submission, linking to the full image.
    // The image URL is the same one the username in this row links to.
    var thumbLink = document.getElementById('classificationThumbLink');
    var thumbImg = document.getElementById('classificationThumb');
    if (thumbLink && thumbImg) {
      var rowEl = target.closest ? target.closest('.row') : null;
      var nameLink = rowEl ? rowEl.querySelector('.name-link') : null;
      var imgHref = nameLink ? (nameLink.getAttribute('href') || '') : '';
      if (imgHref && imgHref !== '#') {
        thumbImg.onerror = function(){ thumbLink.hidden = true; };
        thumbLink.href = imgHref;
        thumbImg.src = imgHref;
        thumbLink.hidden = false;
      } else {
        thumbLink.hidden = true;
        thumbLink.removeAttribute('href');
        thumbImg.removeAttribute('src');
      }
    }

    pop.classList.add('is-open');
    return;
  }

  if (target.classList.contains('upvote-btn')) {
    var key = target.getAttribute('data-entry-key') || '';
    submitUpvote(key);
  }
});

async function fetchSpin(){
  if (isSpinning || spinFetchInFlight) return;
  spinFetchInFlight = true;
  try {
    var spin = await fetchJson('queue.php?spin=1', { cache: 'no-store' }, 5000);
    var ts = spin && spin.ts ? parseInt(spin.ts, 10) : 0;
    if (!spinReady) {
      spinReady = true;
      lastSpinTs = ts;
      return;
    }
    if (ts > 0 && ts > lastSpinTs) {
      lastSpinTs = ts;
      playSpin(spin);
    }
  } catch (err) {
    console.error(err);
  } finally {
    spinFetchInFlight = false;
  }
}

async function tick(){
  if (tickInFlight) return;
  tickInFlight = true;
  try {
    if (!document.hidden) {
      await fetchSpin();
      if (!isSpinning) await fetchQueue();
    }
    refreshUpvoteButtons();
  } finally {
    tickInFlight = false;
  }
}

tick();
setInterval(tick, 3000);
setInterval(refreshUpvoteButtons, 1000);
document.addEventListener('visibilitychange', function(){
  if (!document.hidden) tick();
});
</script>
<footer class="site-legal" style="width:100%;flex-basis:100%;margin:0 auto;padding:20px 16px 28px;text-align:center;font:13px/20px 'Helvetica Neue',Helvetica,Arial,sans-serif;opacity:.8">
  <a href="https://www.actualeducation.net/privacy" style="color:inherit;text-decoration:underline">Privacy Policy</a> &middot;
  <a href="https://www.actualeducation.net/terms" style="color:inherit;text-decoration:underline">Terms of Service</a>
</footer>
</body>
</html>
