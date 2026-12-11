<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
$u = current_user();
if (!$u || $u['role'] !== 'admin') { http_response_code(403); echo '<!doctype html><meta charset="utf-8"><p style="font-family:sans-serif;padding:30px">Kun administratorer. <a href="index.html">Til Flokka</a></p>'; exit; }
start_session();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Ugyldig forespørgsel'); }
    $id = (string)($_POST['id'] ?? ''); $act = (string)($_POST['act'] ?? '');
    $st = pdo()->prepare('SELECT * FROM users WHERE id=?'); $st->execute([$id]); $t = $st->fetch();
    if ($t) {
        if ($act === 'role' && in_array($_POST['v'] ?? '', ['member', 'mod', 'admin'], true)) {
            if ($t['id'] === $u['id'] && $_POST['v'] !== 'admin') $msg = 'Du kan ikke fjerne din egen administratorrolle.';
            else { pdo()->prepare('UPDATE users SET role=? WHERE id=?')->execute([$_POST['v'], $id]); $msg = 'Rolle opdateret.'; }
        } elseif ($act === 'plan' && in_array($_POST['v'] ?? '', ['free', 'plus'], true)) {
            pdo()->prepare('UPDATE users SET plan=? WHERE id=?')->execute([$_POST['v'], $id]); $msg = 'Medlemskab opdateret.'; bump();
        } elseif ($act === 'ban') {
            if ($t['id'] === $u['id']) $msg = 'Du kan ikke spærre dig selv.';
            else { pdo()->prepare('UPDATE users SET banned=? WHERE id=?')->execute([$t['banned'] ? 0 : 1, $id]); $msg = $t['banned'] ? 'Kontoen er åbnet.' : 'Kontoen er spærret.'; }
        } elseif ($act === 'reset') {
            $tmp = substr(bin2hex(random_bytes(8)), 0, 12) . 'A1';
            pdo()->prepare('UPDATE users SET pass=? WHERE id=?')->execute([password_hash($tmp, PASSWORD_DEFAULT), $id]);
            $msg = 'Ny midlertidig adgangskode til ' . htmlspecialchars($t['email']) . ': ' . $tmp . ' (vises kun nu)';
        }
    }
}
$users = pdo()->query('SELECT id,email,name,role,plan,banned,created FROM users ORDER BY created')->fetchAll();
$counts = pdo()->query('SELECT coll,COUNT(*) c FROM docs GROUP BY coll')->fetchAll(PDO::FETCH_KEY_PAIR);
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function btn($id, $act, $label, $v = '') {
    return '<form method="post" style="display:inline"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="act" value="' . h($act) . '"><input type="hidden" name="v" value="' . h($v) . '"><button>' . h($label) . '</button></form> ';
}
?><!doctype html><html lang="da"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Flokka admin</title>
<style>body{font:15px/1.5 system-ui,sans-serif;margin:0;background:#F5F8FA;color:#16232E}main{max-width:1000px;margin:0 auto;padding:24px 16px}h1{margin:0 0 4px}table{width:100%;border-collapse:collapse;background:#fff;border-radius:12px;overflow:hidden}th,td{text-align:left;padding:10px 12px;border-bottom:1px solid #E3E9ED;vertical-align:top}th{background:#EEF3F6}button{min-height:34px;border:1px solid #C5D3DB;background:#fff;border-radius:8px;padding:0 10px;cursor:pointer;margin:2px 0}.ok{background:#E4F1F6;padding:12px 14px;border-radius:10px;margin:14px 0;word-break:break-all}.s{color:#566873;font-size:13px}.tag{display:inline-block;padding:1px 8px;border-radius:99px;background:#E4F1F6}.warn{background:#FFE9DF}</style></head><body><main>
<h1>Flokka admin</h1><p class="s"><a href="index.html">← Til Flokka</a> · Indhold: <?php foreach ($counts as $k => $v) echo h($k) . ' ' . (int)$v . ' · '; ?></p>
<?php if ($msg) echo '<div class="ok">' . $msg . '</div>'; ?>
<div style="overflow-x:auto"><table><tr><th>Navn og e-mail</th><th>Rolle</th><th>Medlemskab</th><th>Oprettet</th><th>Handlinger</th></tr>
<?php foreach ($users as $r): ?><tr>
<td><b><?= h($r['name']) ?></b><br><span class="s"><?= h($r['email']) ?></span><?= $r['banned'] ? ' <span class="tag warn">spærret</span>' : '' ?></td>
<td><?= h($r['role']) ?></td><td><?= h($r['plan']) ?></td><td class="s"><?= date('d.m.Y H:i', (int)$r['created']) ?></td>
<td><?= btn($r['id'], 'plan', $r['plan'] === 'plus' ? 'Gør Normalt' : 'Gør Plus', $r['plan'] === 'plus' ? 'free' : 'plus') ?>
<?= $r['role'] !== 'mod' ? btn($r['id'], 'role', 'Gør moderator', 'mod') : btn($r['id'], 'role', 'Fjern moderator', 'member') ?>
<?= $r['role'] !== 'admin' ? btn($r['id'], 'role', 'Gør admin', 'admin') : '' ?>
<?= btn($r['id'], 'reset', 'Ny adgangskode') ?><?= btn($r['id'], 'ban', $r['banned'] ? 'Åbn konto' : 'Spær') ?></td></tr>
<?php endforeach; ?></table></div>
<p class="s">Moderatorer kan skjule opslag og se rapporter i selve Flokka (menuen "Moderation"). Plus kan også sættes af brugerne selv i testtilstand (config.php).</p>
</main></body></html>
