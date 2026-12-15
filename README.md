# Office Hours Submission App

This app powers a live office-hours workflow where students submit screenshots, watch their queue status, upvote entries, and admins manage/resolve the queue.

Current build: `2026-05-12.01` (`BUILD_VERSION` in `admin.php`)

## Main Pages

The site is served from the web root.

- Home (student submit page): `/` (served by `index.html`)
- Admin panel: `/admin.php`
- Student queue view: `/stats.php` (`/queue` redirects here)
- Shorts library (search tutorial videos by topic): `/shorts.html`
- Past questions (search what has already been asked and solved): `/questions.html`
- Video requests (admin): `/video-requests.php`

## How It Works

1. A student submits a username + image from `index.html` to `upload.php`.
2. `upload.php` validates security checks, stores the image in `uploadedImages/`, classifies the screenshot server-side with the `gpt-6-astra` deployment on Azure, and appends an entry to `logs/submissions.json`.
3. Students view the live queue in `stats.php`, which polls `queue.php` every few seconds.
4. Admins manage the queue in `admin.php` (mark done, delete entries, post to Discord forum, or run lottery spin).
5. Queue and spin state are file-based JSON in `logs/` (no database required).

## Student Side

### Submission Flow (`index.html` -> `upload.php`)

- Uses a standard form POST with `multipart/form-data`.
- Fetches CSRF token from `upload.php?action=csrf` before submit.
- Supports click-to-upload, drag/drop, clipboard paste, and camera capture.
- On success/error, `upload.php` returns a confirmation page with queue position.
- Pasted images are accepted from the clipboard when the page receives `Ctrl+V` / `Cmd+V` and the clipboard contains an image.

### Homework Classification

- `homework_classifier.php` provides `classifyHomeworkScreenshot($imageInput)`.
- Classification happens only server-side after upload validation and after the image is saved.
- The Azure API key is read from `azureOpenAIKey`; it is never sent to browser JavaScript.
- The classifier calls the `gpt-6-astra` deployment on the `officehoursmay2026-resource` Azure resource (Responses API) with low verbosity and strict JSON schema output. The endpoint and deployment name are the `HOMEWORK_CLASSIFIER_ENDPOINT` and `HOMEWORK_CLASSIFIER_MODEL` constants in `homework_classifier.php`.
- The model is instructed to classify only. It must not solve the submitted homework problem.
- Successful classifications are stored on the queue entry as `homework_classification`.
- Failed classifications are stored as `homework_classification_error`, so uploads can still enter the queue even if classification fails.
- The stored JSON includes:
  - `detected_subject`
  - `topic`
  - `subtopic`
  - `difficulty_1_to_10`
  - `estimated_time_minutes`
  - `estimated_grade_level`
  - `question_type`
  - `confidence`
  - `extracted_problem_text`
  - `needs_human_review`
  - `reason_for_rating`

### Validation and Protections in `upload.php`

- CSRF token required.
- Honeypot field (`website`) blocks simple bots.
- Queue cap (`MAX_QUEUE`, currently 99).
- Per-IP submit cooldown (`MIN_SECONDS_BETWEEN`, currently 30s).
- Per-IP active queue cap (`MAX_ACTIVE_PER_IP`, currently 2 active questions).
- The same cooldown and cap per browser, tracked with the `submit_client_id` cookie (`MAX_ACTIVE_PER_CLIENT`, currently 2).
- Max file size 10MB.
- Allowed MIME types: JPEG, PNG, GIF, WEBP.
- Image content validation via `getimagesize`.
- Duplicate image detection using SHA-1 hash markers in `logs/`.
- Username moderation against exact/partial banned-word lists.

### Live Queue (`stats.php`)

- Polls `queue.php` every 3 seconds.
- Displays each entry with:
  - Username
  - Submitted time
  - Time in queue (minutes, shown prominently)
  - Subject and difficulty bubbles when classification is available
  - Vote count
  - Odds percentage
  - Link to the uploaded image
- The public `About` button shows the same public classification fields used for Discord/admin display, excluding `extracted_problem_text` and `needs_human_review`.
- If `detected_subject` is `Mathematics`, the public subject bubble displays the `topic` instead.
- Difficulty bubbles use a green-to-red gradient: `1/10` is green, `10/10` is red.
- Supports public upvotes via `POST queue.php?upvote=1`.
- Upvotes have a per-question global 3-minute cooldown. Once a specific question is upvoted, only that question is locked until its timer expires.
- If a winner is selected by admin, the page animates a spin wheel based on saved `logs/spin.json` data.

## Shorts Library (`shorts.html`)

Students search Actual Education's YouTube Shorts and TikToks by topic, and ask for a video when the topic is missing.

- The library is `shorts-library.json`, a hand-grouped static file: one entry per topic, with its YouTube parts (`yt`), TikTok videos (`tt`), search keywords (`k`) and transcript text (`t`). Each video has a label (`l`), id and length in seconds (`s`).
- New videos do not appear on their own. Add them to `shorts-library.json`. Text in `t` is lowercased, with common words dropped and a trailing plural "s" trimmed, to match how `shorts.html` reads the search box.
- Searching happens in the browser: topic titles and keywords first (typos tolerated), then topics whose transcript mentions the phrase.
- `shorts.html?q=chain+rule` opens with that search already run.
- When nothing matches, the request box leads the page. Requests post to `request-video.php` (CSRF token, honeypot, 3 to 80 characters, no links, 8 requests per hour per IP).
- Requests are counted per topic in `logs/video_requests.json`. Similar wordings share one topic ("the chain rule", "chain rules video please"), and each requester counts once per topic. Requester IPs are stored only as salted hashes.
- Admins see the ranked list at `video-requests.php` (same login as `admin.php`), can download it as CSV, and remove a topic once the video is made.
- `video_requests_lib.php` holds the storage helpers shared by both PHP files.

## Past Questions (`questions.html`)

Students search questions already asked in Office Hours. Each match links to the Discord thread and, when they exist, the YouTube recording at its timestamp and the solution images.

The list has two sources: the Discord homework-help forum, which is live, and the help-screenshots archive, a one-off import described at the end of this section.

- The list is `questions-index.json`, built from the Discord homework-help forum by `/root/officehours-question-index/build_index.py`. Root's crontab runs it every 6 hours (`run.sh`, log in `logs/cron.log` there). The file is git-ignored. The same `run.sh` then runs `backfill.py` and `save_images.py`, described below.
- The script uses the solver bot's Discord token from the bot's `local.settings.json`. The token is never given to the web server; the site only reads the JSON.
- Discord image links expire after 12 to 24 hours, and each run swaps in fresh ones. If thumbnails or solutions stop loading, check that the cron job is still running.
- A thread is listed when it has text to search: the classifier's topic and subtopic (posts since May 2026), or a post a student wrote themselves. Thread titles that are just a student's username are never shown.
- Posts that are only a screenshot (everything before May 2026, and later ones where classification failed) were read once on 2026-12-03 by `backfill.py` in the same folder. It uses the same Azure deployment, prompt and schema as `homework_classifier.php` and keeps its answers in `cache/classified.json`. `run.sh` now runs it after every build with `--limit 25 --retry-recent-days 3`, so a queue upload whose classification failed on the site is read here and still gets listed (one Azure call each, finished posts are skipped). If it read anything new, the index is built a second time in the same run. A large first-time run is still started by hand.
- `save_images.py` in the same folder runs last and keeps a compressed copy of every forum image under `images/` there, which the nightly Azure backup covers.
- Thumbnails are built in the browser from the full image link plus the size in the file (`qw`, `qh`), using Discord's image proxy.
- When the admin log holds the classifier's `extracted_problem_text` for a post, its words are added to the search (lowercased, common words dropped), so a pasted question can match. The text itself is not displayed.
- The YouTube link is hidden on end-of-stream leftovers that the solver bot answered later, because nobody worked those on camera.
- Solution images come from the host's replies in the thread (user IDs in `QUESTION_INDEX_STAFF_IDS`, default set in the script) and from the solver bot, whose solutions are labelled as AI-written.
- The builder reads the text of the forum posts that `admin.php` writes: the opening line `Forwarded from the submissions queue` and the lines `YouTube (timestamped)`, `Time worked`, `Detected Subject`, `Topic`, `Subtopic`, `Difficulty`, `Question Type` and `Reason For Rating`. If you rename any of them in `admin.php`, change `build_index.py` too.
- The four counts at the top of `questions.html` (asked, answered, solved on video, written solutions) are counted in the browser from the list. "Answered" means a recording, a solution image or the Solved tag; about 600 of those were answered only by the AI solver.
- The same run writes `questions-stats.json` (the four counts, git-ignored). `index.html` reads it for the "questions answered so far" line, which stays hidden if the file cannot be read. The line sits under the headline on wide screens and below the form on phones, so Upload stays on the first screen.
- Searching happens in the browser, with the same word handling as `shorts.html`. `questions.html?q=related+rates` opens with that search already run.

### Help-screenshots archive

- 1,981 of the questions come from the older Discord help-screenshots channel (January 2023 to October 2025), imported once in December 2026. It is not a live feed. The project is `/root/officehours-help-screenshots`; its `NEXT-STEPS.md` covers what is left to do.
- `build_records.py` there writes `cache/index-records.json`, entries already in the index format. `run.sh` passes that file to `build_index.py --extra`, so every rebuild merges them in.
- Archive entries carry `src: "hs"`, `ch` (the channel id, so the Discord link opens the message) and `qs` (the thumbnail path). The page marks them "from archive".
- Every archive question has an AI-written solution. 1,351 have a YouTube link, found by matching stream captions to the problem text.
- Their images are served from this site, in `help-screenshots/q/` and `help-screenshots/sol/`, so they do not expire the way Discord links do. That folder is git-ignored (333 MB); it is covered by the server backup, and `build_records.py --publish` rebuilds it from the project folder. A fresh checkout shows archive cards with broken images until it is restored.

## Admin Side (`admin.php`)

### Authentication

- Session-based login.
- Admin key must come from environment:
  - `CONNECT_QUEUE_ADMIN_KEY` (preferred), or
  - `CONNECT_ADMIN_SECRET` (fallback)
- If no key is set, `admin.php` fails closed with HTTP 500.

### Admin Actions

- `Mark Done (oldest)`: posts entry #1 to Discord forum, removes it from queue, deletes its image. Entry #1 is the current question once a winner is chosen or marked; with none chosen it is the oldest. The post includes the time worked.
- `Clear All`: removes all queue entries and all uploaded images.
- `Delete #`: removes a specific queue index.
- `Delete Selected`: removes the entries ticked in the queue preview.
- `Delete Suspicious`: removes every entry the admin flags as likely automated (gibberish usernames in the last 45 minutes, or upvote and browser patterns). The button shows how many are flagged. The rules are in `is_suspicious_recent_entry()`.
- `Mark Current #`: makes a chosen entry the current question and moves it to the top, without a lottery or wheel spin.
- `Post #`: posts one queue entry to Discord forum without deleting.
- `Post All`: posts entire queue to Discord forum without deleting.
- `Choose Winner`: weighted lottery pick, marks one entry as winner, moves it to top, writes spin payload for frontend animation. Disabled while a winner is already selected.
- The admin queue preview has a `Class` button per entry. It shows all classification fields except `extracted_problem_text`.

### Lottery Logic

- Each non-winner entry accumulates base votes over time.
- Formula used in both admin and student views:
  - `baseVotes = 10 + floor(ageMinutes * 2)` for the first 45 minutes
  - after 45 minutes, age accumulation increases to 4 votes/minute
  - after 90 minutes, age accumulation increases to 6 votes/minute
  - if the same submitter has multiple active entries, their time-growth is split evenly across those active entries
  - a newly added second-or-later active entry starts with `0` base votes instead of the normal `10`
  - each entry stores accrued growth plus the timestamp of its last settlement, so removing one entry does not retroactively boost the survivor's past growth
  - final votes apply a logarithmic upvote boost: `floor(baseVotes * (1 + log(upvotes + 1)))`
  - classification then applies a priority multiplier based on estimated time and grade level
- Winner entries are excluded from future vote growth/upvotes.

### Classification Priority Multiplier

The queue prioritizes shorter and lower-grade questions after normal time-growth and upvote scoring:

- Estimated time:
  - `<= 5 minutes`: `1.6x`
  - `< 10 minutes`: `1.3x`
  - `10-15 minutes`: `1.0x`
  - `> 15 minutes` and `<= 25 minutes`: `0.65x`
  - `> 25 minutes`: `0.4x`
- Estimated grade level:
  - `< 10`: `1.35x`
  - `10-12`: `1.0x`
  - `13-14`: `0.6x`
  - `15+`: `0.45x`
- The combined multiplier is clamped between `0.25x` and `2.5x`.
- Unclassified entries use `1.0x`.
- The same multiplier is mirrored in:
  - `vote_state.php` for actual lottery/admin scoring
  - `admin.php` live admin display
  - `stats.php` public vote/odds display

## API Endpoints

### `upload.php`

- `GET upload.php?action=csrf` -> `{ "token": "..." }`
- `POST upload.php` -> HTML success/error page

### `request-video.php`

- `GET request-video.php?action=csrf` -> `{ "token": "..." }`
- `POST request-video.php` (`topic`, optional `subject`, `csrf`) -> `{ "ok": true, "count": N, "already": false }`

### `queue.php`

- `GET queue.php` -> sanitized public queue entries
- `GET queue.php?spin=1` -> latest spin event payload
- `POST queue.php?upvote=1` -> upvote response JSON (per-question 3-minute cooldown)
- `GET queue.php?full=1` -> full queue data (admin session required)

Public queue responses include only safe classification fields:

- `classification_subject`
- `classification_difficulty`
- `homework_classification_public`

`homework_classification_public` intentionally excludes `extracted_problem_text` and `needs_human_review`.

## Storage Layout

- `uploadedImages/` - uploaded screenshots
- `logs/submissions.json` - queue source of truth
- `logs/spin.json` - latest spin event for wheel animation
- `logs/upvote_rate.json` - upvote cooldown timestamps keyed by question entry key
- `logs/video_requests.json` - requested video topics and their counts
- `shorts-library.json` - the shorts library (tracked in git, edited by hand)
- `questions-index.json` - past questions for `questions.html` (rebuilt from Discord every 6 hours, not in git)
- `help-screenshots/` - question images and solution cards for the archive questions (not in git)
- `questions-stats.json` - headline counts for the submit page (written by the same run, not in git)
- `rate_limit/` - submit cooldown marker files by IP
- `logs/*.log` - operational/error logs

## Discord Integration

- `admin.php` uses `forumWebhook.php` to post queue items into a Discord forum webhook.
- `upload.php` also attempts best-effort forwarding through `fwdDiscord.php`/webhook helpers.
- Admin-created Discord forum posts include the public `About` classification fields after the `YouTube (timestamped): ...` line when classification is available.
- Discord posts exclude `extracted_problem_text` and `needs_human_review`.
- If `detected_subject` is `Mathematics`, the Discord `Detected Subject` value displays the `topic` instead.
- Configure Discord webhook secrets via environment variables:
  - `DISCORD_FORUM_WEBHOOK` (used by `admin.php` forum posting to selected items)
  - `DISCORD_WEBHOOK` (used by `fwdDiscord.php` to forward all submitted images to a separate/private channel)
- Discord forum tag IDs used by `admin.php`:
  - `OFFICE_HOURS_TAG_ID`: applied to all posts created by this app.
  - `UNSOLVED_TAG_ID`: additional tag applied only to posts created by `Post All` (end-of-stream unsolved queue workflow).
  - These are currently defined in `admin.php` as constants. Update the values there to match your forum's tag IDs.
  - To get a tag ID in Discord, enable Developer Mode, right-click the forum tag, and copy its ID.
- You can optionally configure YouTube timestamp links in admin Discord posts with:
  - `YOUTUBE_API_KEY`
  - `YOUTUBE_CHANNEL_ID`
- If live search returns no usable video, the admin checks the channel's 50 most recent uploads and reads their broadcast details directly. Only broadcasts that have actually started and have not ended are linked; timestamps retain the 60-second offset.

## Requirements

- PHP 5.6+ compatible runtime
- cURL extension (for Discord and YouTube API calls)
- Fileinfo support (`finfo`) recommended for MIME detection
- Writable directories:
  - `logs/`
  - `uploadedImages/`
  - `rate_limit/`

Use `permcheck.php` if you need permission diagnostics.

## Environment Variables (`.env` / Server Env)

Define these in your server environment (or via a `.env` loader if your stack uses one):

- `CONNECT_QUEUE_ADMIN_KEY` (required)
  - Primary admin password used by `admin.php` login.
- `CONNECT_ADMIN_SECRET` (optional fallback)
  - Fallback admin password if `CONNECT_QUEUE_ADMIN_KEY` is not set.
- `DISCORD_FORUM_WEBHOOK` (recommended)
  - Discord forum webhook URL used by `admin.php` when posting queue items/mark-done actions.
- `DISCORD_WEBHOOK` (optional but recommended)
  - Dedicated webhook used by `fwdDiscord.php` for automatic upload forwarding.
  - Does not fall back to `DISCORD_FORUM_WEBHOOK`.
- `YOUTUBE_API_KEY` (optional)
  - YouTube Data API key used to build timestamped live links in admin Discord posts.
- `YOUTUBE_CHANNEL_ID` (optional)
  - Channel ID paired with `YOUTUBE_API_KEY` for live stream lookup.
- `azureOpenAIKey` (required for classification)
  - Azure resource key (Keys and Endpoint, KEY 1) used only by server-side PHP classification.
- `chatGPTKey` (no longer used)
  - OpenAI direct API key the classifier used before the move to Azure; kept only for rollback.

Notes:
- At least one admin key must exist: `CONNECT_QUEUE_ADMIN_KEY` or `CONNECT_ADMIN_SECRET`.
- If `azureOpenAIKey` is configured through PHP-FPM pool `env[...]`, restart PHP-FPM after changing it.
- Keep all webhook URLs and keys out of source control.

## Notes

- This is a file-backed app (JSON/files), not a DB-backed app.
- Keep webhook URLs and admin secrets out of source control for production.
