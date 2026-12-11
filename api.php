<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/rules.php';

$a = $_GET['a'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

function body(): array {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 200000) fail('For stor forespørgsel', 413);
    $j = json_decode($raw ?: '{}', true);
    return is_array($j) ? $j : [];
}
if ($method === 'POST') {
    // Beskytter mod cross-site forespørgsler: kræver egen header (kan ikke sættes af en almindelig formular).
    if (($_SERVER['HTTP_X_FLOKKA'] ?? '') !== '1') fail('Ugyldig forespørgsel', 403);
}
function me_payload(?array $u): array {
    if (!$u) return ['id' => null];
    return ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'plan' => $u['plan']];
}

try {
    switch ($a) {
        case 'me': {
            $u = current_user();
            if (!$u) out(['id' => null, 'invite' => (string)cfg('invite_code', '') !== '']);
            out(me_payload($u));
        }

        case 'register': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $b = body();
            $inv = (string)cfg('invite_code', '');
            if ($inv !== '' && !hash_equals($inv, trim((string)($b['invite'] ?? '')))) fail('Forkert invitationskode.', 403);
            $email = strtolower(trim((string)($b['email'] ?? '')));
            $name = trim(preg_replace('/\s+/', ' ', (string)($b['name'] ?? '')));
            $pass = (string)($b['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail('Skriv en gyldig e-mailadresse.');
            if (mb_strlen($name) < 2 || mb_strlen($name) > 60) fail('Navnet skal være mellem 2 og 60 tegn.');
            if (strlen($pass) < 10) fail('Adgangskoden skal være mindst 10 tegn.');
            if (!rate_check('reg', client_ip(), 8, 3600)) fail('For mange oprettelser. Prøv igen senere.', 429);
            rate_hit('reg', client_ip());
            $first = (int)pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
            $id = 'u' . new_id();
            try {
                pdo()->prepare('INSERT INTO users(id,email,name,pass,role,plan,created) VALUES(?,?,?,?,?,?,?)')
                    ->execute([$id, $email, $name, password_hash($pass, PASSWORD_DEFAULT), $first ? 'admin' : 'member', 'free', time()]);
            } catch (PDOException $e) { fail('Der findes allerede en konto med den e-mailadresse.', 409); }
            start_session(); session_regenerate_id(true); $_SESSION['uid'] = $id;
            out(me_payload(current_user()));
        }

        case 'login': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $b = body();
            $email = strtolower(trim((string)($b['email'] ?? '')));
            $key = client_ip() . '|' . $email;
            if (!rate_check('login', $key, 8, 900)) fail('For mange forsøg. Vent et kvarter og prøv igen.', 429);
            $st = pdo()->prepare('SELECT id,pass,banned FROM users WHERE email=?');
            $st->execute([$email]);
            $r = $st->fetch();
            if (!$r || !password_verify((string)($b['password'] ?? ''), $r['pass'])) { rate_hit('login', $key); fail('Forkert e-mail eller adgangskode.', 401); }
            if ((int)$r['banned']) fail('Kontoen er spærret.', 403);
            start_session(); session_regenerate_id(true); $_SESSION['uid'] = $r['id'];
            out(me_payload(current_user()));
        }

        case 'forgot': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $b = body();
            $email = strtolower(trim((string)($b['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Skriv en gyldig e-mailadresse.');
            if (!rate_check('forgot', client_ip(), 6, 3600) || !rate_check('forgot', $email, 3, 3600)) fail('For mange forsøg. Prøv igen om lidt.', 429);
            rate_hit('forgot', client_ip()); rate_hit('forgot', $email);
            $st = pdo()->prepare('SELECT id,banned FROM users WHERE email=?');
            $st->execute([$email]);
            $r = $st->fetch();
            if ($r && !(int)$r['banned']) {
                $tok = bin2hex(random_bytes(24));
                pdo()->prepare('DELETE FROM resets WHERE user=? OR exp<?')->execute([$r['id'], time()]);
                pdo()->prepare('INSERT INTO resets(hash,user,exp) VALUES(?,?,?)')->execute([hash('sha256', $tok), $r['id'], time() + 3600]);
                $base = rtrim((string)cfg('base_url', ''), '/');
                if ($base === '') {
                    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
                    $base = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
                }
                $link = $base . '/index.html#nulstil=' . $tok;
                $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
                $from = (string)cfg('mail_from', '') ?: 'Flokka <noreply@' . $host . '>';
                $msg = "Hej\r\n\r\nDu har bedt om at nulstille din adgangskode til Flokka.\r\nKlik på linket herunder inden for en time for at vælge en ny:\r\n\r\n" . $link . "\r\n\r\nHar du ikke bedt om det, kan du ignorere denne mail. Din adgangskode er uændret.\r\n\r\nFlokka";
                $ok = @mail($email, '=?UTF-8?B?' . base64_encode('Nulstil din adgangskode til Flokka') . '?=', $msg,
                    "From: $from\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0");
                if (cfg('debug', false) || !$ok) @file_put_contents(cfg('data_dir') . '/mail.log', date('c') . " " . ($ok ? 'sendt' : 'MAIL FEJLEDE') . " til $email: $link\n", FILE_APPEND);
            }
            out(['ok' => true]);
        }

        case 'reset': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $b = body();
            $tok = (string)($b['token'] ?? '');
            $pass = (string)($b['password'] ?? '');
            if (strlen($pass) < 10) fail('Adgangskoden skal være mindst 10 tegn.');
            if (!rate_check('reset', client_ip(), 10, 3600)) fail('For mange forsøg. Prøv igen om lidt.', 429);
            rate_hit('reset', client_ip());
            $st = pdo()->prepare('SELECT user FROM resets WHERE hash=? AND exp>=?');
            $st->execute([hash('sha256', $tok), time()]);
            $r = $st->fetch();
            if (!$r) fail('Linket er udløbet eller allerede brugt. Bed om et nyt.', 400);
            pdo()->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $r['user']]);
            pdo()->prepare('DELETE FROM resets WHERE user=?')->execute([$r['user']]);
            out(['ok' => true]);
        }

        case 'logout':
            start_session(); $_SESSION = []; session_destroy();
            out(['ok' => true]);

        case 'ping': {
            $u = current_user();
            if (!$u) out(['rev' => null], 401);
            out(['rev' => rev()]);
        }

        case 'snapshot': {
            $u = current_user();
            if (!$u) fail('Log ind', 401);
            out(['rev' => rev(), 'cols' => build_snapshot($u), 'me' => me_payload($u)]);
        }

        case 'write': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $u = current_user();
            if (!$u) fail('Log ind', 401);
            if (!rate_check('w', $u['id'], 240, 60)) fail('Du skriver for hurtigt. Prøv igen om lidt.', 429);
            rate_hit('w', $u['id']);
            $b = body();
            $op = (string)($b['op'] ?? '');
            if (!in_array($op, ['set', 'update', 'delete'], true)) fail('Ugyldig handling');
            $pp = parse_path((string)($b['path'] ?? ''));
            if (!$pp) fail('Ugyldig sti');
            [$coll, $id] = $pp;
            $data = $b['data'] ?? null;
            if ($data !== null && !is_array($data)) fail('Ugyldige data');
            if ($data !== null && strlen(json_encode($data)) > 60000) fail('For store data');
            pdo()->exec('BEGIN IMMEDIATE');
            try {
                $old = get_doc($coll, $id);
                $new = null;
                if ($op === 'set') $new = $data;
                elseif ($op === 'update') { if ($old === null) { pdo()->exec('ROLLBACK'); fail('Findes ikke', 404); } $new = array_merge($old, (array)$data); }
                if ($op === 'delete' && $old === null) { pdo()->exec('COMMIT'); out(['ok' => true, 'rev' => rev()]); }
                $err = check_write($u, $coll, $id, $op, $old, $new);
                if ($err) { pdo()->exec('ROLLBACK'); fail($err, 403); }
                if ($op === 'delete') {
                    del_doc($coll, $id);
                    if ($coll === 'messages' || $coll === 'groupMessages') pdo()->prepare('DELETE FROM msg_reads WHERE mid=?')->execute([$id]);
                } else {
                    if ($old === null && in_array($coll, STAMP_ON_CREATE, true)) $new['at'] = now_ms();
                    if ($coll === 'prefs') $new = write_prefs($u, $new);
                    put_doc($coll, $id, $new);
                }
                $r = bump();
                pdo()->exec('COMMIT');
            } catch (Throwable $e) { try { pdo()->exec('ROLLBACK'); } catch (Throwable $x) {} throw $e; }
            out(['ok' => true, 'rev' => $r]);
        }

        case 'upload': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $u = current_user();
            if (!$u) fail('Log ind', 401);
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('Upload mislykkedes');
            if ($f['size'] > 8 * 1024 * 1024) fail('Billedet er for stort (maks. 8 MB)');
            $q = pdo()->prepare('SELECT COUNT(*) FROM assets WHERE owner=?'); $q->execute([$u['id']]);
            if ((int)$q->fetchColumn() >= (int)cfg('max_assets_per_user', 40)) fail('Du har uploadet det maksimale antal billeder.');
            $raw = file_get_contents($f['tmp_name']);
            $info = @getimagesizefromstring($raw);
            if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) fail('Kun billeder (JPG, PNG, WebP, GIF)');
            if ($info[0] * $info[1] > 40_000_000) fail('Billedet har for mange pixels');
            $im = @imagecreatefromstring($raw);
            if (!$im) fail('Billedet kunne ikke læses');
            $w = imagesx($im); $h = imagesy($im); $max = 1600;
            if (max($w, $h) > $max) {
                $k = $max / max($w, $h);
                $im2 = imagescale($im, (int)round($w * $k), (int)round($h * $k));
                if ($im2) { imagedestroy($im); $im = $im2; }
            }
            // Gengemmes som ny JPEG: fjerner EXIF, placering og alt skjult indhold.
            $bg = imagecreatetruecolor(imagesx($im), imagesy($im));
            imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
            imagecopy($bg, $im, 0, 0, 0, 0, imagesx($im), imagesy($im));
            $id = new_id(12);
            $path = cfg('data_dir') . '/uploads/' . $id . '.jpg';
            if (!imagejpeg($bg, $path, 85)) fail('Billedet kunne ikke gemmes', 500);
            imagedestroy($im); imagedestroy($bg);
            pdo()->prepare('INSERT INTO assets(id,owner,created,bytes) VALUES(?,?,?,?)')->execute([$id, $u['id'], time(), filesize($path)]);
            out(['id' => $id, 'sizeBytes' => filesize($path), 'contentType' => 'image/jpeg']);
        }

        case 'assetdelete': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $u = current_user(); if (!$u) fail('Log ind', 401);
            $id = (string)(body()['id'] ?? '');
            $q = pdo()->prepare('SELECT owner FROM assets WHERE id=?'); $q->execute([$id]);
            $o = $q->fetchColumn();
            if ($o === false) out(['ok' => true]);
            if ($o !== $u['id'] && !is_mod($u)) fail('Ikke dit billede', 403);
            @unlink(cfg('data_dir') . '/uploads/' . basename($id) . '.jpg');
            pdo()->prepare('DELETE FROM assets WHERE id=?')->execute([$id]);
            out(['ok' => true]);
        }

        case 'deleteme': {
            if ($method !== 'POST') fail('POST kræves', 405);
            $u = current_user(); if (!$u) fail('Log ind', 401);
            if ($u['role'] === 'admin' && (int)pdo()->query('SELECT COUNT(*) FROM users WHERE role="admin"')->fetchColumn() <= 1) fail('Du er den eneste administrator. Gør en anden til administrator først.', 409);
            $uid = $u['id'];
            pdo()->exec('BEGIN IMMEDIATE');
            foreach (pdo()->query('SELECT coll,id,data FROM docs')->fetchAll(PDO::FETCH_NUM) as [$c, $i, $j]) {
                $d = json_decode($j, true);
                $mine = ($c === 'members' || $c === 'reactions' || $c === 'prefs') ? $i === $uid
                    : (($d['by'] ?? null) === $uid || ($d['u'] ?? null) === $uid || ($d['from'] ?? null) === $uid || ($d['to'] ?? null) === $uid);
                if ($mine) del_doc($c, $i);
            }
            $q = pdo()->prepare('SELECT id FROM assets WHERE owner=?'); $q->execute([$uid]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $aid) @unlink(cfg('data_dir') . '/uploads/' . basename($aid) . '.jpg');
            pdo()->prepare('DELETE FROM assets WHERE owner=?')->execute([$uid]);
            pdo()->prepare('DELETE FROM msg_reads WHERE user=?')->execute([$uid]);
            pdo()->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);
            bump();
            pdo()->exec('COMMIT');
            start_session(); $_SESSION = []; session_destroy();
            out(['ok' => true]);
        }
    }
    fail('Ukendt handling', 404);
} catch (Throwable $e) {
    error_log('Flokka: ' . $e->getMessage());
    $msg = 'Der skete en fejl på serveren.';
    if (cfg('debug', false)) $msg .= ' [' . $e->getMessage() . ']';
    fail($msg, 500);
}
