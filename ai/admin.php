<?php
declare(strict_types=1);

/*
 * jinvut AI — Admin panel only (separate from api.php).
 * Put this file beside api.php in the same hosting folder (htdocs).
 * Open:  /admin        (or /v1/admin, or admin.php directly)
 * Uses the exact same data storage as api.php.
 */

session_start();

/* ---------------- storage (same as api.php) ---------------- */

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

function setting(string $key): ?string
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    return $row ? (string)$row['value'] : null;
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function admin_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? '/admin'), '?');
    return ($https ? 'https' : 'http') . '://' . $host . $path;
}

/* ---------------- admin panel ---------------- */

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$adminSet = setting('admin_pass_hash') !== null;
$loggedIn = !empty($_SESSION['admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['flash'] = 'Bad request. Try again.';
        header('Location: ' . admin_url());
        exit;
    }
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'setup' && !$adminSet) {
        $pass = (string)($_POST['password'] ?? '');
        if (strlen($pass) < 8 || $pass !== (string)($_POST['password2'] ?? '')) {
            $_SESSION['flash'] = 'Password must be at least 8 characters and match.';
        } else {
            set_setting('admin_pass_hash', password_hash($pass, PASSWORD_DEFAULT));
            $_SESSION['admin'] = true;
            $_SESSION['flash'] = 'Admin password set.';
        }
    } elseif ($act === 'login' && $adminSet) {
        if (password_verify((string)($_POST['password'] ?? ''), (string)setting('admin_pass_hash'))) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        } else {
            $_SESSION['flash'] = 'Wrong password.';
        }
    } elseif ($act === 'logout') {
        unset($_SESSION['admin']);
    } elseif ($loggedIn && $act === 'add_key') {
        $name = substr(trim((string)($_POST['name'] ?? 'User')), 0, 60) ?: 'User';
        $key = strtoupper(trim((string)($_POST['key'] ?? '')));
        if (!preg_match('/^[A-Z0-9]{8}$/', $key)) {
            $_SESSION['flash'] = 'API key must be exactly 8 characters (letters and numbers).';
        } else {
            try {
                $tokens = max(0, (int)($_POST['tokens'] ?? 100));
                db()->prepare('INSERT INTO api_keys (name, key_hash, key_plain, tokens, tokens_total, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$name, hash('sha256', $key), $key, $tokens, $tokens, time()]);
                $_SESSION['flash'] = 'API key added for ' . $name . '.';
            } catch (Throwable $e) {
                $_SESSION['flash'] = 'That API key already exists.';
            }
        }
    } elseif ($loggedIn && $act === 'add_tokens') {
        $id = (int)($_POST['id'] ?? 0);
        $amount = (int)($_POST['amount'] ?? 0);
        db()->prepare('UPDATE api_keys SET tokens = MAX(0, tokens + ?),
            tokens_total = MAX(0, tokens_total + ?) WHERE id = ?')
            ->execute([$amount, $amount, $id]);
        $_SESSION['flash'] = 'Tokens updated.';
    } elseif ($loggedIn && $act === 'toggle_key') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('UPDATE api_keys SET active = 1 - active WHERE id = ?')->execute([$id]);
        $_SESSION['flash'] = 'Updated.';
    } elseif ($loggedIn && $act === 'delete_key') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('DELETE FROM api_keys WHERE id = ?')->execute([$id]);
        $_SESSION['flash'] = 'API key deleted.';
    } elseif ($loggedIn && $act === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        if (!password_verify($current, (string)setting('admin_pass_hash'))) {
            $_SESSION['flash'] = 'Current password is wrong.';
        } elseif (strlen($new) < 8) {
            $_SESSION['flash'] = 'New password must be at least 8 characters.';
        } else {
            set_setting('admin_pass_hash', password_hash($new, PASSWORD_DEFAULT));
            $_SESSION['flash'] = 'Admin password changed.';
        }
    }
    header('Location: ' . admin_url());
    exit;
}

$users = [];
$stats = ['users' => 0, 'online' => 0, 'jobs' => 0, 'waiting' => 0];
if ($loggedIn) {
    $users = db()->query("SELECT api_keys.*,
        (SELECT COUNT(*) FROM jobs WHERE jobs.api_key_id = api_keys.id) AS job_count,
        (SELECT COUNT(*) FROM jobs WHERE jobs.api_key_id = api_keys.id
         AND jobs.status IN ('pending','running')) AS waiting
        FROM api_keys ORDER BY api_keys.id ASC")->fetchAll();
    $stats['users'] = count($users);
    foreach ($users as $u) {
        if (time() - (int)$u['last_seen'] <= 20 && !empty($u['active'])) {
            $stats['online']++;
        }
        $stats['jobs'] += (int)$u['job_count'];
        $stats['waiting'] += (int)$u['waiting'];
    }
}
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20512%20512%22%3E%0A%20%20%3Cdefs%3E%0A%20%20%20%20%3ClinearGradient%20id%3D%22g%22%20x1%3D%220%22%20y1%3D%220%22%20x2%3D%221%22%20y2%3D%221%22%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%220%22%20stop-color%3D%22%237c3aed%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%22.55%22%20stop-color%3D%22%23c026d3%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%221%22%20stop-color%3D%22%23e879f9%22%2F%3E%0A%20%20%20%20%3C%2FlinearGradient%3E%0A%20%20%3C%2Fdefs%3E%0A%20%20%3Crect%20width%3D%22512%22%20height%3D%22512%22%20rx%3D%22118%22%20fill%3D%22url%28%23g%29%22%2F%3E%0A%20%20%3Crect%20x%3D%2226%22%20y%3D%2226%22%20width%3D%22460%22%20height%3D%22460%22%20rx%3D%2298%22%20fill%3D%22none%22%20stroke%3D%22rgba%28255%2C255%2C255%2C.35%29%22%20stroke-width%3D%226%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M330%20118v190c0%2062-38%2096-102%2096-38%200-70-14-94-40l44-52c14%2016%2030%2024%2048%2024%2024%200%2038-14%2038-42V118h66z%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Ccircle%20cx%3D%22376%22%20cy%3D%22128%22%20r%3D%2230%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M398%20300l14%2040%2040%2014-40%2014-14%2040-14-40-40-14%2040-14z%22%20fill%3D%22%23fde68a%22%2F%3E%0A%3C%2Fsvg%3E">
<link rel="apple-touch-icon" href="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20512%20512%22%3E%0A%20%20%3Cdefs%3E%0A%20%20%20%20%3ClinearGradient%20id%3D%22g%22%20x1%3D%220%22%20y1%3D%220%22%20x2%3D%221%22%20y2%3D%221%22%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%220%22%20stop-color%3D%22%237c3aed%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%22.55%22%20stop-color%3D%22%23c026d3%22%2F%3E%0A%20%20%20%20%20%20%3Cstop%20offset%3D%221%22%20stop-color%3D%22%23e879f9%22%2F%3E%0A%20%20%20%20%3C%2FlinearGradient%3E%0A%20%20%3C%2Fdefs%3E%0A%20%20%3Crect%20width%3D%22512%22%20height%3D%22512%22%20rx%3D%22118%22%20fill%3D%22url%28%23g%29%22%2F%3E%0A%20%20%3Crect%20x%3D%2226%22%20y%3D%2226%22%20width%3D%22460%22%20height%3D%22460%22%20rx%3D%2298%22%20fill%3D%22none%22%20stroke%3D%22rgba%28255%2C255%2C255%2C.35%29%22%20stroke-width%3D%226%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M330%20118v190c0%2062-38%2096-102%2096-38%200-70-14-94-40l44-52c14%2016%2030%2024%2048%2024%2024%200%2038-14%2038-42V118h66z%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Ccircle%20cx%3D%22376%22%20cy%3D%22128%22%20r%3D%2230%22%20fill%3D%22%23fff%22%2F%3E%0A%20%20%3Cpath%20d%3D%22M398%20300l14%2040%2040%2014-40%2014-14%2040-14-40-40-14%2040-14z%22%20fill%3D%22%23fde68a%22%2F%3E%0A%3C%2Fsvg%3E">
<title>jinvut AI — Admin</title>
<style>
:root{--bg:#fbfbfe;--panel:#ffffff;--panel2:#f7f7f8;--line:#e7e4f2;--text:#0b0b12;
--muted:#5b5b6b;--accent:#6d28f5;--accent2:#c026d3;--green:#16a34a;--red:#dc2626}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
background:radial-gradient(900px 520px at 12% -8%,rgba(109,40,245,.16),transparent 60%),
radial-gradient(820px 480px at 92% -4%,rgba(217,70,239,.12),transparent 60%),var(--bg);
color:var(--text);min-height:100vh}
.wrap{max-width:980px;margin:0 auto;padding:26px 20px 80px}
.top{display:flex;align-items:center;gap:14px;margin-bottom:8px}
.logo{font-size:26px;font-weight:900;letter-spacing:-.8px;margin-right:auto}
.logo span{background:linear-gradient(90deg,var(--accent),var(--accent2));-webkit-background-clip:text;background-clip:text;color:transparent}
h1{font-size:clamp(32px,5vw,48px);letter-spacing:-1.6px;margin:22px 0 8px;font-weight:900}
.sub{color:var(--muted);margin:0 0 22px;line-height:1.65}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin:20px 0}
.stat{background:rgba(255,255,255,.85);border:1px solid var(--line);border-radius:24px;padding:22px;
box-shadow:0 20px 50px rgba(80,40,180,.08)}
.stat b{font-size:36px;display:block;letter-spacing:-1.2px;background:linear-gradient(90deg,var(--accent),var(--accent2));
-webkit-background-clip:text;background-clip:text;color:transparent}
.stat span{color:var(--muted);font-size:11.5px;font-weight:800;text-transform:uppercase;letter-spacing:1.2px}
.card{background:rgba(255,255,255,.88);border:1px solid var(--line);border-radius:30px;padding:28px;margin:18px 0;
box-shadow:0 30px 80px rgba(80,40,180,.10)}
.card h2{margin:0 0 6px;font-size:23px;letter-spacing:-.5px;font-weight:900}
label{display:block;margin:14px 0 6px;font-weight:700;font-size:14px}
input{width:100%;padding:13px 16px;border-radius:16px;border:1px solid var(--line);
background:var(--panel2);color:var(--text);font:inherit;outline:none}
input:focus{border-color:var(--accent);background:#fff}
button{cursor:pointer;font:inherit;font-weight:800;border-radius:99px;padding:12px 24px;border:0;
background:linear-gradient(135deg,var(--accent),var(--accent2));color:#fff}
button.ghost{background:#fff;border:1px solid var(--line);color:var(--text)}
button.small{padding:8px 16px;font-size:13px}
.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;align-items:center}
.flash{background:#dcf7e8;border:1px solid #a7e8c3;color:#065f46;
padding:14px 18px;border-radius:18px;margin:16px 0;font-weight:700}
.user{border:1px solid var(--line);background:var(--panel2);border-radius:24px;padding:20px;margin:12px 0}
.user .head{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;font-weight:900;font-size:17px}
.badge{font-size:11px;padding:5px 12px;border-radius:99px;border:1px solid var(--line);background:#fff;
color:var(--muted);text-transform:uppercase;letter-spacing:.7px;font-weight:800}
.badge.on{color:var(--green);border-color:#a7e8c3;background:#dcf7e8}
.badge.off{color:var(--red);border-color:#fecaca;background:#fee2e2}
.meta{color:var(--muted);font-size:13.5px;margin-top:6px;line-height:1.65}
.meta code{background:#efe7ff;color:var(--accent);padding:2px 8px;border-radius:8px;font-weight:700}
.center{max-width:440px;margin:44px auto}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:640px){.grid{grid-template-columns:1fr}.wrap{padding:20px 14px 70px}
.card{padding:24px 20px;border-radius:24px}.stats{grid-template-columns:1fr 1fr}}
</style></head><body><div class="wrap">
<div class="top"><div class="logo">jinvut <span>AI</span></div>
<?php if ($loggedIn): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="logout"><button class="ghost small">Logout</button></form>
<?php endif; ?></div>
<?php if ($flash): ?><div class="flash"><?=h((string)$flash)?></div><?php endif; ?>

<?php if (!$adminSet): ?>
<div class="card center"><h2>Set admin password</h2>
<p class="sub">First visit. This password protects the admin panel.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="setup">
<label>Admin password</label><input name="password" type="password" required minlength="8" autocomplete="new-password">
<label>Repeat password</label><input name="password2" type="password" required minlength="8" autocomplete="new-password">
<div class="actions"><button>Set password</button></div></form></div>

<?php elseif (!$loggedIn): ?>
<div class="card center"><h2>Admin login</h2>
<p class="sub">Enter the admin password.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="login">
<label>Password</label><input name="password" type="password" required autocomplete="current-password">
<div class="actions"><button style="width:100%">Log in</button></div></form></div>

<?php else: ?>
<h1>Admin panel</h1>
<p class="sub">Every API key is one user with their own Muse. Turn a key off and that user stops instantly.</p>
<div class="stats">
  <div class="stat"><b><?=$stats['users']?></b><span>Users</span></div>
  <div class="stat"><b><?=$stats['online']?></b><span>Workers online</span></div>
  <div class="stat"><b><?=$stats['jobs']?></b><span>Total jobs</span></div>
  <div class="stat"><b><?=$stats['waiting']?></b><span>Waiting now</span></div>
</div>

<div class="card"><h2>Add API key</h2>
<p class="sub">The user's Muse generates an 8-character key and sends it to you. Add it here with their name.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="add_key">
<div class="grid">
<div><label>User name</label><input name="name" placeholder="Rahim" maxlength="60" required></div>
<div><label>API key (8 characters)</label><input name="key" placeholder="AB12CD34" maxlength="8" required
style="text-transform:uppercase"></div>
</div>
<div class="actions"><button>Add user</button></div></form></div>

<div class="card"><h2>Users</h2>
<?php if (!$users): ?><p class="sub">No users yet. Add the first API key above.</p><?php endif; ?>
<?php foreach ($users as $u):
  $online = time() - (int)$u['last_seen'] <= 20 && !empty($u['active']); ?>
<div class="user">
  <div class="head"><span><?=h((string)$u['name'])?></span>
  <span class="badge <?=empty($u['active']) ? 'off' : ($online ? 'on' : '')?>">
  <?=empty($u['active']) ? 'API off' : ($online ? 'Worker online' : 'Worker offline')?></span></div>
  <div class="meta">API key: <code><?=h((string)($u['key_plain'] ?? '—'))?></code></div>
  <?php if (!empty($u['account_tokens_left'])): ?>
  <div class="meta">Account tokens left: <b><?=h((string)$u['account_tokens_left'])?></b>
  • Account used: <b><?=h((string)($u['account_tokens_used_percent'] ?? '0'))?>%</b>
  • Weekly used: <b><?=h((string)($u['account_weekly_used_percent'] ?? '0'))?>%</b>
  <?= !empty($u['account_reset']) ? '• resets ' . h((string)$u['account_reset']) : '' ?></div>
  <?php endif; ?>
  <div class="meta">User #<?=(int)$u['id']?> • joined <?=h(date('Y-m-d H:i', (int)$u['created_at']))?>
  • <?=(int)$u['job_count']?> jobs • <?=(int)$u['waiting']?> waiting
  <?= $u['last_used'] ? '• last API use ' . h(date('Y-m-d H:i', (int)$u['last_used'])) : '• API never used' ?></div>
  <div class="actions">
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="toggle_key">
<input type="hidden" name="id" value="<?=(int)$u['id']?>">
<button class="ghost small"><?=empty($u['active']) ? 'Turn API on' : 'Turn API off'?></button></form>
<form method="post" onsubmit="return confirm('Delete this user and their API key?')">
<input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="delete_key">
<input type="hidden" name="id" value="<?=(int)$u['id']?>">
<button class="ghost small">Delete</button></form>
  </div>
</div>
<?php endforeach; ?></div>

<div class="card"><h2>Change admin password</h2>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>">
<input type="hidden" name="action" value="change_password">
<div class="grid">
<div><label>Current password</label><input name="current_password" type="password" required autocomplete="current-password"></div>
<div><label>New password</label><input name="new_password" type="password" required minlength="8" autocomplete="new-password"></div>
</div>
<div class="actions"><button class="ghost">Change password</button></div></form></div>
<?php endif; ?>
</div></body></html>
<?php
exit;
