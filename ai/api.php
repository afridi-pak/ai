<?php
declare(strict_types=1);

/*
 * jinvut AI — API only. No admin panel in this file.
 *
 * Public docs:  GET  v1
 * Admin panel:  separate file admin.php  ->  GET  /admin
 *
 * Client API (header X-Api-Key: KEY  or  ?key=KEY):
 *   POST v1?action=generate     {"prompt":"...","kind":"image","count":1}
 *   GET  v1?action=status&id=5
 *   GET  v1?action=file&id=5&i=0
 *   GET  v1?action=jobs&limit=20
 *   POST v1?action=cancel&id=5
 *   GET  v1?action=health
 *   Simple URL: v1?key=KEY&img=a+cat | &video=a+cat&duration=20
 *               v1?key=KEY&status=5  | &file=5
 *
 * Worker API (app.py, same API key): worker_ping, worker_poll,
 *   worker_progress, worker_fail, worker_complete, worker_reference
 *
 * Each API key belongs to one Muse. Jobs sent with a key only go to
 * the app.py running with that same key.
 */


/* ---------------- storage ---------------- */

function data_dir(): string
{
    $env = getenv('AI_API_DATA_DIR');
    if ($env) {
        $dir = rtrim($env, '/');
    } else {
        $docRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
        $dir = $docRoot !== ''
            ? dirname($docRoot) . '/ai-api-data'
            : __DIR__ . '/ai-api-data';
    }
    foreach (['', '/uploads', '/results'] as $sub) {
        if (!is_dir($dir . $sub)) {
            @mkdir($dir . $sub, 0775, true);
        }
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = __DIR__ . '/ai-api-data';
        foreach (['', '/uploads', '/results'] as $sub) {
            if (!is_dir($dir . $sub)) {
                @mkdir($dir . $sub, 0775, true);
            }
        }
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    if (!is_file($dir . '/index.html')) {
        @file_put_contents($dir . '/index.html', '');
    }
    return $dir;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . data_dir() . '/api.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        key TEXT PRIMARY KEY, value TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS api_keys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        key_hash TEXT NOT NULL UNIQUE,
        active INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL,
        last_seen INTEGER NOT NULL DEFAULT 0,
        last_used INTEGER
    )");
    $cols = array_column($pdo->query('PRAGMA table_info(api_keys)')->fetchAll(), 'name');
    if (!in_array('key_plain', $cols, true)) {
        $pdo->exec('ALTER TABLE api_keys ADD COLUMN key_plain TEXT');
    }
    if (!in_array('tokens', $cols, true)) {
        $pdo->exec('ALTER TABLE api_keys ADD COLUMN tokens INTEGER NOT NULL DEFAULT 100');
    }
    if (!in_array('tokens_used', $cols, true)) {
        $pdo->exec('ALTER TABLE api_keys ADD COLUMN tokens_used INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('tokens_total', $cols, true)) {
        $pdo->exec('ALTER TABLE api_keys ADD COLUMN tokens_total INTEGER NOT NULL DEFAULT 0');
        $pdo->exec('UPDATE api_keys SET tokens_total = tokens + tokens_used');
    }
    foreach (['account_tokens_left' => 'TEXT',
              'account_tokens_left_number' => 'INTEGER',
              'account_tokens_used_percent' => 'REAL',
              'account_weekly_used_percent' => 'REAL',
              'account_reset' => 'TEXT',
              'account_tokens_updated' => 'INTEGER'] as $col => $type) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE api_keys ADD COLUMN $col $type");
        }
    }
    $jobCols = array_column($pdo->query('PRAGMA table_info(jobs)')->fetchAll(), 'name');
    if ($jobCols && !in_array('cost', $jobCols, true)) {
        $pdo->exec('ALTER TABLE jobs ADD COLUMN cost INTEGER NOT NULL DEFAULT 0');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        api_key_id INTEGER NOT NULL,
        kind TEXT NOT NULL,
        prompt TEXT NOT NULL,
        count INTEGER NOT NULL DEFAULT 1,
        duration INTEGER NOT NULL DEFAULT 10,
        reference_file TEXT,
        reference_name TEXT,
        status TEXT NOT NULL DEFAULT 'pending',
        progress INTEGER NOT NULL DEFAULT 0,
        message TEXT NOT NULL DEFAULT '',
        error TEXT NOT NULL DEFAULT '',
        result_files TEXT NOT NULL DEFAULT '[]',
        created_at INTEGER NOT NULL,
        claimed_at INTEGER,
        completed_at INTEGER
    )");
    return $pdo;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : [];
}

function ext_of(string $name): string
{
    return strtolower(pathinfo($name, PATHINFO_EXTENSION));
}

function mime_of(string $path): string
{
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $path) : false;
    return $mime ?: 'application/octet-stream';
}

function api_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? '/v1'), '?');
    return ($https ? 'https' : 'http') . '://' . $host . $path;
}

function detect_from_prompt(string $prompt, string $kind, int $count, int $duration): array
{
    $p = strtr(strtolower($prompt), [
        '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
        '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
    ]);
    if (preg_match('/(\d+)\s*(min|minute|minutes|মিনিট)/u', $p, $m)) {
        $duration = max(1, min(60, (int)$m[1] * 60));
    } elseif (preg_match('/(\d+)\s*(sec|second|seconds|সেকেন্ড)/u', $p, $m)) {
        $duration = max(1, min(60, (int)$m[1]));
    }
    if (preg_match('/(\d+)\s*(images|photos|pictures|টা ছবি|টি ছবি)/u', $p, $m)) {
        $count = max(1, min(10, (int)$m[1]));
    }
    if ($kind === 'auto' || $kind === '') {
        $kind = 'image';
        foreach (['video', 'clip', 'reel', 'animation', 'animate', 'movie', 'film',
                  'ভিডিও', 'ক্লিপ', 'রিল', 'অ্যানিমেশন', 'মুভি', 'সিনেমা'] as $w) {
            if (strpos($p, $w) !== false) {
                $kind = 'video';
                break;
            }
        }
        if ($kind === 'image' && preg_match('/\d+\s*(sec|second|seconds|min|minute|minutes|সেকেন্ড|মিনিট)/u', $p)) {
            $kind = 'video';
        }
    }
    return [$kind, $count, $duration];
}

function job_public(array $job): array
{
    $results = json_decode((string)$job['result_files'], true);
    if (!is_array($results)) {
        $results = [];
    }
    $urls = [];
    foreach (array_keys($results) as $i) {
        $urls[] = api_url() . '?action=file&id=' . (int)$job['id'] . '&i=' . (int)$i;
    }
    return [
        'id' => (int)$job['id'],
        'kind' => $job['kind'],
        'prompt' => $job['prompt'],
        'count' => (int)$job['count'],
        'duration' => (int)$job['duration'],
        'status' => $job['status'],
        'progress' => (int)$job['progress'],
        'message' => $job['message'],
        'error' => $job['error'],
        'has_reference' => !empty($job['reference_file']),
        'results' => $urls,
        'created_at' => (int)$job['created_at'],
    ];
}

/* ---------------- API key auth ---------------- */

function api_key_auth(bool $worker = false): array
{
    $key = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
    if ($key === '' && isset($_SERVER['HTTP_AUTHORIZATION'])
        && stripos((string)$_SERVER['HTTP_AUTHORIZATION'], 'Bearer ') === 0) {
        $key = trim(substr((string)$_SERVER['HTTP_AUTHORIZATION'], 7));
    }
    if ($key === '') {
        $key = (string)($_GET['key'] ?? '');
    }
    if ($key === '') {
        json_out(['ok' => false, 'error' => 'Missing API key'], 401);
    }
    $stmt = db()->prepare('SELECT * FROM api_keys WHERE key_hash = ?');
    $stmt->execute([hash('sha256', $key)]);
    $row = $stmt->fetch();
    if (!$row) {
        json_out(['ok' => false, 'error' => 'Invalid API key'], 401);
    }
    if (empty($row['active'])) {
        json_out(['ok' => false, 'error' => 'This API key is turned off. Contact admin.'], 403);
    }
    if ($worker) {
        db()->prepare('UPDATE api_keys SET last_seen = ? WHERE id = ?')
            ->execute([time(), (int)$row['id']]);
    } else {
        db()->prepare('UPDATE api_keys SET last_used = ? WHERE id = ?')
            ->execute([time(), (int)$row['id']]);
    }
    return $row;
}

/* ---------------- routing ---------------- */

$action = (string)($_GET['action'] ?? '');

// Simple URL form
if ($action === '' && isset($_GET['key'])) {
    if (isset($_GET['img'])) {
        $action = 'generate';
        $_GET['kind'] = 'image';
        $_GET['prompt'] = (string)$_GET['img'];
    } elseif (isset($_GET['video'])) {
        $action = 'generate';
        $_GET['kind'] = 'video';
        $_GET['prompt'] = (string)$_GET['video'];
    } elseif (isset($_GET['status'])) {
        $action = 'status';
        $_GET['id'] = (string)$_GET['status'];
    } elseif (isset($_GET['file'])) {
        $action = 'file';
        $_GET['id'] = (string)$_GET['file'];
    } elseif (isset($_GET['tokens'])) {
        $action = 'tokens';
    }
}

/* ---------------- public docs ---------------- */

if ($action === '') {
    $url = api_url();
    ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20512%20512%22%3E%0A%20%20%3Cdefs%3E%0A%20%20%20%20%3ClinearGradient%20id%3D%22g%22%20x1%3D%220%22%20y1%3D%220%22%20x2%3D%221%22%20y2%3D%221%22%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%220%22%20stop-color%3D%22%237c3aed%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%22.55%22%20stop-color%3D%22%23c026d3%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%221%22%20stop-color%3D%22%23e879f9%22%2F%3E%0A%20%20%20%20%3C%2FlinearGradient%3E%0A%20%20%3C%2Fdefs%3E%0A%20%20%3Crect%20width%3D%22512%22%20height%3D%22512%22%20rx%3D%22118%22%20fill%3D%22url%28%23g%29%22%2F%3E%0A%20%20%3Crect%20x%3D%2226%22%20y%3D%2226%22%20width%3D%22460%22%20height%3D%22460%22%20rx%3D%2298%22%20fill%3D%22none%22%20stroke%3D%22rgba%28255%2C255%2C255%2C.35%29%22%20stroke-width%3D%226%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M330%20118v190c0%2062-38%2096-102%2096-38%200-70-14-94-40l44-52c14%2016%2030%2024%2048%2024%2024%200%2038-14%2038-42V118h66z%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Ccircle%20cx%3D%22376%22%20cy%3D%22128%22%20r%3D%2230%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M398%20300l14%2040%2040%2014-40%2014-14%2040-14-40-40-14%2040-14z%22%20fill%3D%22%23fde68a%22%2F%3E%0A%3C%2Fsvg%3E">
<link rel="apple-touch-icon" href="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20512%20512%22%3E%0A%20%20%3Cdefs%3E%0A%20%20%20%20%3ClinearGradient%20id%3D%22g%22%20x1%3D%220%22%20y1%3D%220%22%20x2%3D%221%22%20y2%3D%221%22%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%220%22%20stop-color%3D%22%237c3aed%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%22.55%22%20stop-color%3D%22%23c026d3%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%221%22%20stop-color%3D%22%23e879f9%22%2F%3E%0A%20%20%20%20%3C%2FlinearGradient%3E%0A%20%20%3C%2Fdefs%3E%0A%20%20%3Crect%20width%3D%22512%22%20height%3D%22512%22%20rx%3D%22118%22%20fill%3D%22url%28%23g%29%22%2F%3E%0A%20%20%3Crect%20x%3D%2226%22%20y%3D%2226%22%20width%3D%22460%22%20height%3D%22460%22%20rx%3D%2298%22%20fill%3D%22none%22%20stroke%3D%22rgba%28255%2C255%2C255%2C.35%29%22%20stroke-width%3D%226%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M330%20118v190c0%2062-38%2096-102%2096-38%200-70-14-94-40l44-52c14%2016%2030%2024%2048%2024%2024%200%2038-14%2038-42V118h66z%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Ccircle%20cx%3D%22376%22%20cy%3D%22128%22%20r%3D%2230%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M398%20300l14%2040%2040%2014-40%2014-14%2040-14-40-40-14%2040-14z%22%20fill%3D%22%23fde68a%22%2F%3E%0A%3C%2Fsvg%3E">
<title>jinvut AI — API Docs</title>
<style>
:root{--bg:#fff;--text:#0f0f12;--muted:#6e7280;--line:#e6e7ec;--panel2:#f7f7fa;--accent:#6d28f5}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
background:var(--bg);color:var(--text)}
.wrap{max-width:880px;margin:0 auto;padding:28px 18px 80px}
.logo{font-size:26px;font-weight:850;letter-spacing:-.5px}
.kicker{color:var(--accent);font-weight:800;letter-spacing:3px;font-size:12px;text-transform:uppercase;margin-top:44px}
h1{font-size:clamp(34px,6vw,54px);letter-spacing:-1.6px;margin:14px 0 10px}
h2{margin:34px 0 8px;font-size:22px;letter-spacing:-.4px}
p{color:var(--muted);line-height:1.65}
pre{background:var(--panel2);border:1.5px solid var(--line);border-radius:16px;padding:16px;overflow-x:auto;
font-size:13px;line-height:1.6}
code{font-family:ui-monospace,Menlo,Consolas,monospace}
table{width:100%;border-collapse:collapse;font-size:14px}
td,th{padding:9px 10px;border-bottom:1px solid var(--line);text-align:left}
th{color:var(--muted)}
</style></head><body><div class="wrap">
<div class="logo">jinvut AI</div>
<div class="kicker">Image &amp; video generation API</div>
<h1>API Docs</h1>
<p>One API key per user. The key is 8 characters. Send it as the
<b>X-Api-Key</b> header, or as <b>?key=</b> in the simple URL form.
Jobs sent with a key are made by that user's own Muse.</p>

<h2>Simple URL form</h2>
<pre><code><?=h($url)?>?key=YOUR_KEY&amp;img=a+village+at+sunset
<?=h($url)?>?key=YOUR_KEY&amp;video=funny+cat&amp;duration=20
<?=h($url)?>?key=YOUR_KEY&amp;status=JOB_ID
<?=h($url)?>?key=YOUR_KEY&amp;file=JOB_ID
<?=h($url)?>?key=YOUR_KEY&amp;tokens=1</code></pre>
<p>Use <b>+</b> instead of spaces. Add <b>&amp;count=2</b> for more images.</p>

<h2>Create a job</h2>
<pre><code>POST <?=h($url)?>?action=generate
X-Api-Key: YOUR_KEY
Content-Type: application/json

{"kind": "image", "prompt": "a village at sunset", "count": 1}
{"kind": "video", "prompt": "a funny cat", "duration": 20}
{"prompt": "a 20 second video of a funny cat"}</code></pre>
<p>Kind is optional — without it, image or video is understood from the prompt.
Response: <code>{"ok": true, "job_id": 5, "status": "pending"}</code>.
Reference image: multipart form with the image in the <b>reference</b> file field.
The reference photo works for image and video jobs — the result matches
the character, clothes, place and style in the photo.</p>
<pre><code>curl -X POST "<?=h($url)?>?action=generate" \
  -H "X-Api-Key: YOUR_KEY" \
  -F "kind=video" \
  -F "prompt=a funny cat dancing" \
  -F "duration=20" \
  -F "reference=@photo.jpg"</code></pre>

<h2>Account tokens</h2>
<p>See the account's real Muse tokens — how many are left and how much
was used. The worker reports this every 5 minutes, and the admin panel
shows it under each user.</p>
<pre><code>GET <?=h($url)?>?action=tokens
X-Api-Key: YOUR_KEY

{"ok": true, "account_tokens_left": "30B",
 "account_tokens_used_percent": "0%",
 "account_weekly_used_percent": "17%",
 "account_reset": "Dec 14 at 6:55 AM +06"}</code></pre>

<h2>Status and download</h2>
<pre><code>GET <?=h($url)?>?action=status&amp;id=5
X-Api-Key: YOUR_KEY

GET <?=h($url)?>?action=file&amp;id=5&amp;i=0
X-Api-Key: YOUR_KEY</code></pre>
<p>Poll every 3–5 seconds. Status: <b>pending → running → done</b> or <b>failed</b>.</p>

<h2>More endpoints</h2>
<table>
<tr><th>Endpoint</th><th>What it does</th></tr>
<tr><td><code>GET ?action=jobs&amp;limit=20</code></td><td>Your latest jobs</td></tr>
<tr><td><code>POST ?action=cancel&amp;id=5</code></td><td>Cancel a pending job</td></tr>
<tr><td><code>GET ?action=tokens</code></td><td>Your account's real tokens left and used</td></tr>
<tr><td><code>GET ?action=health</code></td><td>Your worker online?</td></tr>
</table>

<h2>Worker API — build your own worker</h2>
<p>Each user's Muse runs a small worker program that makes the jobs
sent with that user's key. This section is the full reference for
writing such a worker from scratch; no other file is needed. The
worker uses the same 8-character API key as the client API, sent as
the <b>X-Api-Key</b> header on every request.</p>
<p><b>Getting a key:</b> the worker generates its own key — 8 random
uppercase letters/digits, for example <code>K7X2P9QA</code> — saves it
locally, and shows it to the owner. The owner adds the key, with the
user's name, in the admin panel. Until then every worker request
answers <b>401</b>; the worker keeps running and comes online by
itself once the key is added. If the admin turns the key off,
requests answer <b>403</b>; the worker keeps running and reconnects
by itself when the key is turned back on. Telling the owner when the
key is added, and if it is turned off or back on, is appreciated.</p>
<p><b>Claiming jobs:</b> poll every 5 seconds. A non-null job is
already claimed for this key and its status is <code>running</code>.</p>
<pre><code>POST <?=h($url)?>?action=worker_poll
X-Api-Key: YOUR_KEY

{"ok": true, "job": null}
{"ok": true, "job": {"id": 5, "kind": "image", "prompt": "a village",
 "count": 1, "duration": 10, "status": "running", "progress": 5,
 "has_reference": false}}</code></pre>
<p>Job fields: <b>kind</b> is <code>image</code> or <code>video</code>;
<b>count</b> is how many images (1–10); <b>duration</b> is the video
length in seconds (max 60 — longer videos are made from ~10 second
clips joined into one MP4). If <b>has_reference</b> is true, download
the reference image first and match its character, clothes, place and
style:</p>
<pre><code>GET <?=h($url)?>?action=worker_reference&amp;id=5
X-Api-Key: YOUR_KEY</code></pre>
<p><b>Progress and failure</b> (JSON body):</p>
<pre><code>POST <?=h($url)?>?action=worker_progress
{"job_id": 5, "progress": 50, "message": "Generating..."}

POST <?=h($url)?>?action=worker_fail
{"job_id": 5, "error": "One line in English"}</code></pre>
<p><b>Delivering the result:</b> multipart form with <b>job_id</b> and
the result file(s) in the <b>files[]</b> field (png/jpg/webp for
images, mp4 for video, max 200 MB each). The job then becomes
<code>done</code> and the client downloads it with
<code>?action=file</code>. Results are delivered only through this
upload, not in chat.</p>
<pre><code>POST <?=h($url)?>?action=worker_complete
X-Api-Key: YOUR_KEY
Content-Type: multipart/form-data

job_id=5
files[]=@job-5-1.png</code></pre>
<p><b>Staying online:</b> <code>worker_poll</code> itself counts as the
heartbeat — the admin panel shows the worker online when it polled in
the last 20 seconds. <code>POST ?action=worker_ping</code> is a
heartbeat without claiming a job. Either request may carry the
account's real token figures as a JSON body, which the admin panel
and <code>?action=tokens</code> then show; reporting every 5 minutes
is enough:</p>
<pre><code>{"account_tokens_left": "30B", "account_tokens_used_percent": 0,
 "account_weekly_used_percent": 17,
 "account_reset": "Dec 14 at 6:55 AM +06"}</code></pre>
<p>A worker is normally kept running 24/7 as a service with
restart-always, plus a watchdog that checks every 20 seconds and
restarts it if it stopped.</p>

<h2>Limits and errors</h2>
<table>
<tr><th>Code</th><th>Meaning</th></tr>
<tr><td>401</td><td>Missing or wrong API key</td></tr>
<tr><td>403</td><td>API key turned off by admin</td></tr>
<tr><td>404</td><td>Job or file not found</td></tr>
<tr><td>422</td><td>Bad prompt or options</td></tr>
<tr><td>429</td><td>Queue full — max 5 of your jobs waiting</td></tr>
</table>
<p>Images: 1–10 per job. Video: up to 60 seconds.</p>

<h2>Python example</h2>
<pre><code>import time, requests

API = "<?=h($url)?>"
H = {"X-Api-Key": "YOUR_KEY"}

job_id = requests.post(API, params={"action": "generate"}, headers=H,
    json={"prompt": "a village at sunset"}).json()["job_id"]

while True:
    job = requests.get(API, params={"action": "status", "id": job_id}, headers=H).json()["job"]
    print(job["status"], job["progress"], "%")
    if job["status"] in ("done", "failed"):
        break
    time.sleep(4)

if job["status"] == "done":
    data = requests.get(API, params={"action": "file", "id": job_id, "i": 0}, headers=H).content
    open("result.png", "wb").write(data)</code></pre>
</div></body></html>
    <?php
    exit;
}

/* ---------------- client API ---------------- */

if ($action === 'health') {
    $key = (string)($_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? ''));
    if ($key === '') {
        json_out(['ok' => true]);
    }
    $row = api_key_auth();
    json_out(['ok' => true,
        'worker_online' => time() - (int)$row['last_seen'] <= 20,
        'account_tokens_left' => $row['account_tokens_left'] ?? null,
        'account_tokens_left_number' => isset($row['account_tokens_left_number']) ? (int)$row['account_tokens_left_number'] : null,
        'account_tokens_left_is_exact' => false,
        'account_tokens_used_percent' => isset($row['account_tokens_used_percent'])
            ? rtrim(rtrim(number_format((float)$row['account_tokens_used_percent'], 2), '0'), '.') . '%' : null,
        'account_weekly_used_percent' => isset($row['account_weekly_used_percent'])
            ? rtrim(rtrim(number_format((float)$row['account_weekly_used_percent'], 2), '0'), '.') . '%' : null,
        'account_reset' => $row['account_reset'] ?? null]);
}

if ($action === 'tokens' || $action === 'balance') {
    $row = api_key_auth();
    json_out(['ok' => true,
        'account_tokens_left' => $row['account_tokens_left'] ?? null,
        'account_tokens_left_number' => isset($row['account_tokens_left_number']) ? (int)$row['account_tokens_left_number'] : null,
        'account_tokens_left_is_exact' => false,
        'account_tokens_used_percent' => isset($row['account_tokens_used_percent'])
            ? rtrim(rtrim(number_format((float)$row['account_tokens_used_percent'], 2), '0'), '.') . '%' : null,
        'account_weekly_used_percent' => isset($row['account_weekly_used_percent'])
            ? rtrim(rtrim(number_format((float)$row['account_weekly_used_percent'], 2), '0'), '.') . '%' : null,
        'account_reset' => $row['account_reset'] ?? null]);
}

if ($action === 'generate') {
    $apiKey = api_key_auth();
    $input = read_json_body();
    if (!$input) {
        $input = array_merge($_GET, $_POST);
    }
    $kind = (string)($input['kind'] ?? 'auto');
    $prompt = trim((string)($input['prompt'] ?? ''));
    $count = max(1, min(10, (int)($input['count'] ?? 1)));
    $duration = max(1, min(60, (int)($input['duration'] ?? ($input['sec'] ?? 10))));
    [$kind, $count, $duration] = detect_from_prompt($prompt, $kind, $count, $duration);
    if (!in_array($kind, ['image', 'video'], true) || $prompt === '' || strlen($prompt) > 4000) {
        json_out(['ok' => false, 'error' => 'A prompt is required'], 422);
    }
    $stmt = db()->prepare("SELECT COUNT(*) FROM jobs
        WHERE status IN ('pending','running') AND api_key_id = ?");
    $stmt->execute([(int)$apiKey['id']]);
    if ((int)$stmt->fetchColumn() >= 5) {
        json_out(['ok' => false, 'error' => 'Queue full, wait for some jobs to finish'], 429);
    }
    $refFile = null;
    $refName = null;
    if (!empty($_FILES['reference']) && (int)$_FILES['reference']['error'] !== UPLOAD_ERR_NO_FILE) {
        $f = $_FILES['reference'];
        $ext = ext_of((string)$f['name']);
        $mime = ((int)$f['error'] === UPLOAD_ERR_OK) ? mime_of((string)$f['tmp_name']) : '';
        if ((int)$f['error'] !== UPLOAD_ERR_OK || (int)$f['size'] > 10 * 1024 * 1024
            || !in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)
            || strpos($mime, 'image/') !== 0) {
            json_out(['ok' => false, 'error' => 'Reference must be an image up to 10 MB'], 422);
        }
        $refName = basename((string)$f['name']);
        $refFile = 'ref-' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file((string)$f['tmp_name'], data_dir() . '/uploads/' . $refFile)) {
            json_out(['ok' => false, 'error' => 'Reference upload failed'], 500);
        }
    }
    $cost = 0;
    $stmt = db()->prepare('INSERT INTO jobs
        (api_key_id, kind, prompt, count, duration, cost, reference_file, reference_name, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([(int)$apiKey['id'], $kind, $prompt, $count, $duration, $cost,
        $refFile, $refName, time()]);
    json_out(['ok' => true, 'job_id' => (int)db()->lastInsertId(),
        'kind' => $kind, 'status' => 'pending']);
}

if ($action === 'status') {
    $apiKey = api_key_auth();
    $stmt = db()->prepare('SELECT * FROM jobs WHERE id = ? AND api_key_id = ?');
    $stmt->execute([(int)($_GET['id'] ?? 0), (int)$apiKey['id']]);
    $job = $stmt->fetch();
    if (!$job) {
        json_out(['ok' => false, 'error' => 'Job not found'], 404);
    }
    json_out(['ok' => true,
        'worker_online' => time() - (int)$apiKey['last_seen'] <= 20,
        'job' => job_public($job)]);
}

if ($action === 'jobs') {
    $apiKey = api_key_auth();
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    $stmt = db()->prepare('SELECT * FROM jobs WHERE api_key_id = ? ORDER BY id DESC LIMIT ?');
    $stmt->bindValue(1, (int)$apiKey['id'], PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    json_out(['ok' => true,
        'jobs' => array_map('job_public', $stmt->fetchAll())]);
}

if ($action === 'cancel') {
    $apiKey = api_key_auth();
    $stmt = db()->prepare("UPDATE jobs SET status = 'failed', error = 'Cancelled',
        message = 'Cancelled', completed_at = ?
        WHERE id = ? AND status = 'pending' AND api_key_id = ?");
    $stmt->execute([time(), (int)($_GET['id'] ?? 0), (int)$apiKey['id']]);
    $cancelled = $stmt->rowCount() === 1;
    if ($cancelled) {
        db()->prepare('UPDATE api_keys SET tokens = tokens +
            COALESCE((SELECT cost FROM jobs WHERE id = ?), 0),
            tokens_used = MAX(0, tokens_used -
            COALESCE((SELECT cost FROM jobs WHERE id = ?), 0)) WHERE id = ?')
            ->execute([(int)($_GET['id'] ?? 0), (int)($_GET['id'] ?? 0), (int)$apiKey['id']]);
    }
    json_out(['ok' => true, 'cancelled' => $cancelled]);
}

if ($action === 'file') {
    $apiKey = api_key_auth();
    $i = max(0, (int)($_GET['i'] ?? 0));
    $stmt = db()->prepare('SELECT * FROM jobs WHERE id = ? AND api_key_id = ?');
    $stmt->execute([(int)($_GET['id'] ?? 0), (int)$apiKey['id']]);
    $job = $stmt->fetch();
    $results = $job ? json_decode((string)$job['result_files'], true) : null;
    if (!is_array($results) || !isset($results[$i])) {
        json_out(['ok' => false, 'error' => 'File not found'], 404);
    }
    $path = data_dir() . '/results/' . basename((string)$results[$i]);
    if (!is_file($path)) {
        json_out(['ok' => false, 'error' => 'File missing'], 404);
    }
    header('Content-Type: ' . mime_of($path));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="'
        . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path)) . '"');
    readfile($path);
    exit;
}

/* ---------------- worker API (app.py) ---------------- */

function save_account_tokens(int $id): void {
    $body = read_json_body();
    if (!$body || !isset($body['account_tokens_left'])) {
        return;
    }
    db()->prepare('UPDATE api_keys SET account_tokens_left = ?,
        account_tokens_left_number = ?,
        account_tokens_used_percent = ?, account_weekly_used_percent = ?,
        account_reset = ?, account_tokens_updated = ? WHERE id = ?')
        ->execute([
            substr((string)$body['account_tokens_left'], 0, 20),
            isset($body['account_tokens_left_number']) ? (int)$body['account_tokens_left_number'] : null,
            isset($body['account_tokens_used_percent']) ? (float)$body['account_tokens_used_percent'] : null,
            isset($body['account_weekly_used_percent']) ? (float)$body['account_weekly_used_percent'] : null,
            isset($body['account_reset']) ? substr((string)$body['account_reset'], 0, 80) : null,
            time(), $id,
        ]);
}

if ($action === 'worker_ping') {
    $apiKey = api_key_auth(true);
    save_account_tokens((int)$apiKey['id']);
    json_out(['ok' => true, 'worker' => 'online']);
}

if ($action === 'worker_poll') {
    $apiKey = api_key_auth(true);
    save_account_tokens((int)$apiKey['id']);
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        // VPS off/reset mid-job: if the worker was silent for over a
        // minute it restarted, so its running job goes back to pending
        // right away. The 35-minute rule is only a final safety net.
        $wasOffline = time() - (int)($apiKey['last_seen'] ?? 0) > 60;
        $pdo->prepare("UPDATE jobs SET status = 'pending', progress = 0,
            message = 'Waiting for worker', claimed_at = NULL
            WHERE status = 'running' AND api_key_id = ?
            AND claimed_at IS NOT NULL AND claimed_at < ?")
            ->execute([(int)$apiKey['id'],
                $wasOffline ? time() : time() - 35 * 60]);
        $stmt = $pdo->prepare("SELECT * FROM jobs
            WHERE status = 'pending' AND api_key_id = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([(int)$apiKey['id']]);
        $job = $stmt->fetch();
        if ($job) {
            $upd = $pdo->prepare("UPDATE jobs SET status = 'running', progress = 5,
                message = 'Worker picked up the job', claimed_at = ?
                WHERE id = ? AND status = 'pending'");
            $upd->execute([time(), (int)$job['id']]);
            if ($upd->rowCount() !== 1) {
                $job = null;
            } else {
                $job['status'] = 'running';
                $job['progress'] = 5;
            }
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        json_out(['ok' => false, 'error' => 'Queue error'], 500);
    }
    json_out(['ok' => true, 'job' => $job ? job_public($job) : null]);
}

if ($action === 'worker_reference') {
    $apiKey = api_key_auth(true);
    $stmt = db()->prepare('SELECT * FROM jobs WHERE id = ? AND api_key_id = ?');
    $stmt->execute([(int)($_GET['id'] ?? 0), (int)$apiKey['id']]);
    $job = $stmt->fetch();
    if (!$job || empty($job['reference_file'])) {
        json_out(['ok' => false, 'error' => 'No reference file'], 404);
    }
    $path = data_dir() . '/uploads/' . basename((string)$job['reference_file']);
    if (!is_file($path)) {
        json_out(['ok' => false, 'error' => 'Reference file missing'], 404);
    }
    header('Content-Type: ' . mime_of($path));
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="'
        . preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$job['reference_name'])) . '"');
    readfile($path);
    exit;
}

if ($action === 'worker_progress' || $action === 'worker_fail') {
    $apiKey = api_key_auth(true);
    $body = read_json_body();
    $id = (int)($body['job_id'] ?? 0);
    if ($action === 'worker_progress') {
        $stmt = db()->prepare("UPDATE jobs SET progress = ?, message = ?
            WHERE id = ? AND status = 'running' AND api_key_id = ?");
        $stmt->execute([
            max(0, min(99, (int)($body['progress'] ?? 0))),
            substr(trim((string)($body['message'] ?? 'Generating...')), 0, 200),
            $id, (int)$apiKey['id'],
        ]);
    } else {
        $stmt = db()->prepare("UPDATE jobs SET status = 'failed', error = ?,
            message = 'Failed', completed_at = ?
            WHERE id = ? AND status = 'running' AND api_key_id = ?");
        $stmt->execute([
            substr(trim((string)($body['error'] ?? 'Generation failed')), 0, 500),
            time(), $id, (int)$apiKey['id'],
        ]);
        if ($stmt->rowCount() === 1) {
            db()->prepare('UPDATE api_keys SET tokens = tokens +
                COALESCE((SELECT cost FROM jobs WHERE id = ?), 0),
                tokens_used = MAX(0, tokens_used -
                COALESCE((SELECT cost FROM jobs WHERE id = ?), 0)) WHERE id = ?')
                ->execute([$id, $id, (int)$apiKey['id']]);
        }
    }
    json_out(['ok' => true, 'updated' => $stmt->rowCount() === 1]);
}

if ($action === 'worker_complete') {
    $apiKey = api_key_auth(true);
    $id = (int)($_POST['job_id'] ?? 0);
    $stmt = db()->prepare("SELECT * FROM jobs
        WHERE id = ? AND status = 'running' AND api_key_id = ?");
    $stmt->execute([$id, (int)$apiKey['id']]);
    if (!$stmt->fetch()) {
        json_out(['ok' => false, 'error' => 'Job is not running'], 404);
    }
    $files = [];
    if (!empty($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
        foreach ($_FILES['files']['name'] as $i => $name) {
            $files[] = [
                'name' => (string)$name,
                'tmp_name' => (string)($_FILES['files']['tmp_name'][$i] ?? ''),
                'error' => (int)($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int)($_FILES['files']['size'][$i] ?? 0),
            ];
        }
    } elseif (!empty($_FILES['file'])) {
        $files[] = [
            'name' => (string)$_FILES['file']['name'],
            'tmp_name' => (string)$_FILES['file']['tmp_name'],
            'error' => (int)$_FILES['file']['error'],
            'size' => (int)$_FILES['file']['size'],
        ];
    }
    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'webm', 'mov'];
    $saved = [];
    foreach ($files as $f) {
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] <= 0 || $f['size'] > 200 * 1024 * 1024) {
            continue;
        }
        $ext = ext_of($f['name']);
        if (!in_array($ext, $allowed, true)) {
            continue;
        }
        $mime = mime_of($f['tmp_name']);
        if (strpos($mime, 'image/') !== 0 && strpos($mime, 'video/') !== 0) {
            continue;
        }
        $name = 'job-' . $id . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (move_uploaded_file($f['tmp_name'], data_dir() . '/results/' . $name)) {
            $saved[] = $name;
        }
    }
    if (!$saved) {
        json_out(['ok' => false, 'error' => 'No valid result file received'], 422);
    }
    db()->prepare("UPDATE jobs SET status = 'done', progress = 100,
        message = 'Completed', error = '', result_files = ?, completed_at = ?
        WHERE id = ? AND status = 'running'")
        ->execute([json_encode($saved), time(), $id]);
    json_out(['ok' => true, 'files' => count($saved)]);
}

json_out(['ok' => false, 'error' => 'Unknown action'], 404);
