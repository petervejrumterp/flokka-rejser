<?php
declare(strict_types=1);

$CFG = require is_file(__DIR__ . '/config.php') ? __DIR__ . '/config.php' : __DIR__ . '/config.sample.php';
date_default_timezone_set($CFG['timezone'] ?? 'Europe/Copenhagen');

function cfg(string $k, $d = null) { global $CFG; return $CFG[$k] ?? $d; }

function out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

function pdo(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dir = cfg('data_dir');
    foreach ([$dir, $dir . '/uploads', $dir . '/sessions'] as $d) {
        if (!is_dir($d)) @mkdir($d, 0775, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!file_exists($htaccess)) @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
    $pdo = new PDO('sqlite:' . $dir . '/flokka.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    try { $pdo->exec('PRAGMA journal_mode=WAL'); } catch (Throwable $e) {}
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users(
        id TEXT PRIMARY KEY, email TEXT UNIQUE NOT NULL, name TEXT NOT NULL, pass TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT "member", plan TEXT NOT NULL DEFAULT "free",
        banned INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS docs(
        coll TEXT NOT NULL, id TEXT NOT NULL, data TEXT NOT NULL, rev INTEGER NOT NULL,
        PRIMARY KEY(coll,id))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS resets(hash TEXT PRIMARY KEY, user TEXT NOT NULL, exp INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v INTEGER NOT NULL)');
    $pdo->exec('INSERT OR IGNORE INTO meta(k,v) VALUES("rev",1)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS msg_reads(user TEXT NOT NULL, day TEXT NOT NULL, mid TEXT NOT NULL, PRIMARY KEY(user,day,mid))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS assets(id TEXT PRIMARY KEY, owner TEXT NOT NULL, created INTEGER NOT NULL, bytes INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS attempts(kind TEXT NOT NULL, k TEXT NOT NULL, t INTEGER NOT NULL)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS attempts_i ON attempts(kind,k,t)');
    return $pdo;
}

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $sp = cfg('data_dir') . '/sessions';
    if (!is_dir($sp)) @mkdir($sp, 0775, true);
    if (is_dir($sp) && is_writable($sp)) session_save_path($sp);
    session_name('flokka');
    session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
    session_start();
}

function current_user(): ?array {
    start_session();
    $id = $_SESSION['uid'] ?? null;
    if (!$id) return null;
    $st = pdo()->prepare('SELECT id,email,name,role,plan,banned FROM users WHERE id=?');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u || (int)$u['banned']) return null;
    return $u;
}
function is_mod(array $u): bool { return in_array($u['role'], ['mod', 'admin'], true); }
function has_plus(array $u): bool { return $u['plan'] === 'plus' || is_mod($u); }

function today_key(): string { return date('Y') . '-' . (int)date('n') . '-' . (int)date('j'); }
function day_start_ms(): int { return (int)(strtotime('today') * 1000); }
function now_ms(): int { return (int)round(microtime(true) * 1000); }
function bump(): int {
    pdo()->exec('UPDATE meta SET v=v+1 WHERE k="rev"');
    return (int)pdo()->query('SELECT v FROM meta WHERE k="rev"')->fetchColumn();
}
function rev(): int { return (int)pdo()->query('SELECT v FROM meta WHERE k="rev"')->fetchColumn(); }

function get_doc(string $coll, string $id): ?array {
    $st = pdo()->prepare('SELECT data FROM docs WHERE coll=? AND id=?');
    $st->execute([$coll, $id]);
    $r = $st->fetchColumn();
    return $r === false ? null : json_decode($r, true);
}
function put_doc(string $coll, string $id, array $data): void {
    $st = pdo()->prepare('INSERT OR REPLACE INTO docs(coll,id,data,rev) VALUES(?,?,?,?)');
    $st->execute([$coll, $id, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), rev() + 1]);
}
function del_doc(string $coll, string $id): void {
    $st = pdo()->prepare('DELETE FROM docs WHERE coll=? AND id=?');
    $st->execute([$coll, $id]);
}
function rate_check(string $kind, string $key, int $max, int $window): bool {
    $pdo = pdo();
    $pdo->prepare('DELETE FROM attempts WHERE t<?')->execute([time() - 86400]);
    $st = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE kind=? AND k=? AND t>?');
    $st->execute([$kind, $key, time() - $window]);
    return (int)$st->fetchColumn() < $max;
}
function rate_hit(string $kind, string $key): void {
    pdo()->prepare('INSERT INTO attempts(kind,k,t) VALUES(?,?,?)')->execute([$kind, $key, time()]);
}
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0'; }
function new_id(int $bytes = 8): string { return bin2hex(random_bytes($bytes)); }
