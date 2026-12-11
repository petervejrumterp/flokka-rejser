<?php
declare(strict_types=1);
/* Adgangsregler, håndhævet på serveren. */

const COLLS = ['posts','comments','requests','messages','reports','modlog','groups','groupMembers','groupMessages','groupEvents','groupRsvp','members','reactions'];
const STAMP_ON_CREATE = ['posts','comments','requests','messages','reports','modlog','groups','groupMembers','groupMessages','groupEvents','groupRsvp'];

function group_member_status(string $g, string $uid): string {
    $d = get_doc('groupMembers', $g . '__' . $uid);
    return $d['status'] ?? '';
}
function is_group_member(string $g, string $uid): bool { return group_member_status($g, $uid) === 'member'; }

function parse_path(string $path): ?array {
    $p = explode('/', $path);
    if (count($p) === 4 && $p[0] === 'data' && $p[1] === 'users' && $p[3] === 'prefs') return ['prefs', $p[2]];
    if (count($p) === 2 && in_array($p[0], COLLS, true)) return [$p[0], $p[1]];
    return null;
}

/** Returnerer null hvis tilladt, ellers en fejltekst. */
function check_write(array $u, string $coll, string $id, string $op, ?array $old, ?array $new): ?string {
    $uid = $u['id']; $mod = is_mod($u);
    if (!preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $id)) return 'Ugyldigt id';
    if ($op !== 'delete' && $new === null) return 'Mangler data';
    $by = fn(?array $d) => $d['by'] ?? null;

    switch ($coll) {
        case 'members': case 'reactions': case 'prefs':
            return $id === $uid ? null : 'Du kan kun ændre dine egne data';

        case 'posts': case 'comments':
            if ($old === null) return ($by($new) === $uid) ? null : 'Forkert forfatter';
            if (!$mod && $by($old) !== $uid) return 'Ikke dit indhold';
            if ($op !== 'delete') {
                if (($new['by'] ?? null) !== ($old['by'] ?? null)) return 'Forfatter kan ikke ændres';
                if (!$mod && (($old['status'] ?? '') === 'hidden' || ($new['status'] ?? '') === 'hidden') && ($old['status'] ?? '') !== ($new['status'] ?? '')) return 'Kun moderatorer kan skjule eller gendanne';
                if (!$mod && ($old['status'] ?? '') === 'hidden') return 'Indholdet er skjult af en moderator';
            }
            return null;

        case 'requests':
            if ($op === 'delete') return ($old && (($old['from'] ?? '') === $uid || ($old['to'] ?? '') === $uid)) ? null : 'Ikke din anmodning';
            if ($old === null) {
                if (($new['from'] ?? '') !== $uid || ($new['to'] ?? '') === $uid || ($new['status'] ?? '') !== 'pending') return 'Ugyldig anmodning';
                if (!get_doc('members', (string)($new['to'] ?? ''))) return 'Medlemmet findes ikke';
                return null;
            }
            if (($old['to'] ?? '') !== $uid) return 'Kun modtageren kan svare';
            if (($new['from'] ?? '') !== ($old['from'] ?? '') || ($new['to'] ?? '') !== ($old['to'] ?? '')) return 'Parterne kan ikke ændres';
            if (!in_array($new['status'] ?? '', ['accepted', 'declined'], true)) return 'Ugyldig status';
            return null;

        case 'messages':
            if ($op === 'delete') return ($old && $by($old) === $uid) ? null : 'Ikke din besked';
            if ($old !== null) return 'Beskeder kan ikke redigeres';
            if ($by($new) !== $uid) return 'Forkert afsender';
            $r = get_doc('requests', (string)($new['conv'] ?? ''));
            if (!$r || ($r['status'] ?? '') !== 'accepted' || !in_array($uid, [$r['from'] ?? '', $r['to'] ?? ''], true)) return 'Ingen samtale';
            return limit_check($u);

        case 'reports':
            if ($op === 'delete') return $mod ? null : 'Kun moderatorer';
            if ($old === null) return ($by($new) === $uid && ($new['status'] ?? '') === 'open') ? null : 'Ugyldig rapport';
            return $mod ? null : 'Kun moderatorer';

        case 'modlog':
            return $mod ? null : 'Kun moderatorer';

        case 'groups':
            if ($old === null) return ($by($new) === $uid) ? null : 'Forkert ejer';
            if ($by($old) !== $uid && !$mod) return 'Kun gruppens ejer';
            if ($op !== 'delete' && ($new['by'] ?? null) !== ($old['by'] ?? null)) return 'Ejer kan ikke ændres';
            return null;

        case 'groupMembers':
            $g = (string)(($new ?? $old)['g'] ?? ''); $mu = (string)(($new ?? $old)['u'] ?? '');
            if ($id !== $g . '__' . $mu) return 'Ugyldigt medlemskab';
            $grp = get_doc('groups', $g);
            if (!$grp) return 'Gruppen findes ikke';
            $owner = ($grp['by'] ?? '') === $uid;
            if ($op === 'delete') return ($mu === $uid || $owner || $mod) ? null : 'Ikke tilladt';
            if ($mu === $uid) {
                $st = $new['status'] ?? '';
                if ($old === null) {
                    if ($owner && $st === 'member') return null;                     // ejeren opretter gruppen
                    if ($st === 'member' && ($grp['kind'] ?? '') === 'open') return null; // åben gruppe
                    return 'Gruppen er lukket';
                }
                if (($old['status'] ?? '') === 'invited' && $st === 'member') return null; // accepter invitation
                return $st === ($old['status'] ?? '') ? null : 'Ikke tilladt';
            }
            if ($old === null && ($new['status'] ?? '') === 'invited' && is_group_member($g, $uid)) return null;
            return 'Ikke tilladt';

        case 'groupMessages':
            if ($op === 'delete') {
                if (!$old) return null;
                $grp = get_doc('groups', (string)($old['g'] ?? ''));
                return ($by($old) === $uid || $mod || ($grp && ($grp['by'] ?? '') === $uid)) ? null : 'Ikke tilladt';
            }
            if ($old !== null) return 'Beskeder kan ikke redigeres';
            if ($by($new) !== $uid || !is_group_member((string)($new['g'] ?? ''), $uid)) return 'Ikke medlem';
            return limit_check($u);

        case 'groupEvents':
            if ($old === null) return ($by($new) === $uid && is_group_member((string)($new['g'] ?? ''), $uid)) ? null : 'Ikke medlem';
            $grp = get_doc('groups', (string)($old['g'] ?? ''));
            return ($by($old) === $uid || $mod || ($grp && ($grp['by'] ?? '') === $uid)) ? null : 'Ikke tilladt';

        case 'groupRsvp':
            $e = (string)(($new ?? $old)['e'] ?? ''); $ru = (string)(($new ?? $old)['u'] ?? '');
            if ($ru !== $uid || $id !== $e . '__' . $uid) return 'Ikke tilladt';
            $ev = get_doc('groupEvents', $e);
            return ($ev && is_group_member((string)($ev['g'] ?? ''), $uid)) || $op === 'delete' ? null : 'Ikke medlem';
    }
    return 'Ukendt samling';
}

/** Daglig sendegrænse for normale medlemmer. */
function limit_check(array $u): ?string {
    if (has_plus($u)) return null;
    $since = day_start_ms();
    $st = pdo()->prepare('SELECT data FROM docs WHERE coll IN ("messages","groupMessages")');
    $st->execute();
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) {
        $d = json_decode($j, true);
        if (($d['by'] ?? '') === $u['id'] && (int)($d['at'] ?? 0) >= $since) $n++;
    }
    return $n >= (int)cfg('free_send', 2) ? 'LIMIT: Du har brugt dine beskeder i dag. Plus giver ubegrænset.' : null;
}

/** Hvad må brugeren se? Bygger hele det synlige datasæt. */
function build_snapshot(array $u): array {
    $uid = $u['id']; $mod = is_mod($u); $plus = has_plus($u);
    $st = pdo()->query('SELECT coll,id,data FROM docs');
    $docs = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $docs[$r[0]][$r[1]] = json_decode($r[2], true);

    $reqs = $docs['requests'] ?? [];
    $gm = [];
    foreach (($docs['groupMembers'] ?? []) as $d) if (isset($d['g'], $d['u'])) $gm[$d['g']][$d['u']] = $d['status'] ?? '';
    $evg = [];
    foreach (($docs['groupEvents'] ?? []) as $eid => $d) $evg[$eid] = $d['g'] ?? '';

    $reads = [];
    if (!$plus) {
        $q = pdo()->prepare('SELECT mid FROM msg_reads WHERE user=? AND day=?');
        $q->execute([$uid, today_key()]);
        $reads = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
    }
    $isMem = fn($g) => (($gm[$g][$uid] ?? '') === 'member');

    $out = [];
    foreach (COLLS as $c) {
        $list = [];
        foreach (($docs[$c] ?? []) as $id => $d) {
            switch ($c) {
                case 'requests':
                    if (!in_array($uid, [$d['from'] ?? '', $d['to'] ?? ''], true)) continue 2;
                    break;
                case 'messages':
                    $r = $reqs[$d['conv'] ?? ''] ?? null;
                    if (!$r || !in_array($uid, [$r['from'] ?? '', $r['to'] ?? ''], true)) continue 2;
                    if (!$plus && ($d['by'] ?? '') !== $uid && !isset($reads[$id])) $d['body'] = '';
                    break;
                case 'groupMessages':
                    if (!$isMem($d['g'] ?? '')) continue 2;
                    if (!$plus && ($d['by'] ?? '') !== $uid && !isset($reads[$id])) $d['body'] = '';
                    break;
                case 'groupEvents':
                    if (!$isMem($d['g'] ?? '')) continue 2;
                    break;
                case 'groupRsvp':
                    if (!$isMem($evg[$d['e'] ?? ''] ?? '')) continue 2;
                    break;
                case 'reports': case 'modlog':
                    if (!$mod) continue 2;
                    break;
                case 'members':
                    if (!$plus && $id !== $uid) {
                        if (!empty($d['avatar'])) $d['avatar'] = 'x';
                        if (!empty($d['gallery']) && is_array($d['gallery'])) $d['gallery'] = array_fill(0, count($d['gallery']), 'x');
                    }
                    break;
            }
            $list[] = ['id' => (string)$id, 'd' => $d];
        }
        $out[$c] = $list;
    }
    // Egne private data
    $prefs = $docs['prefs'][$uid] ?? [];
    $prefs['plan'] = $u['plan'];
    if (!$plus) $prefs['rd'] = ['day' => today_key(), 'ids' => array_keys($reads)];
    $out['prefs'] = [['id' => $uid, 'd' => $prefs]];
    return $out;
}

/** Skriv prefs; plan og læsekvote styres af serveren. */
function write_prefs(array $u, array $data): array {
    $plan = $data['plan'] ?? null; $rd = $data['rd'] ?? null;
    unset($data['plan'], $data['rd']);
    if (cfg('allow_self_plus', false) && in_array($plan, ['free', 'plus'], true) && $plan !== $u['plan']) {
        pdo()->prepare('UPDATE users SET plan=? WHERE id=?')->execute([$plan, $u['id']]);
        $u['plan'] = $plan;
    }
    if (!has_plus($u) && is_array($rd) && is_array($rd['ids'] ?? null)) {
        $day = today_key();
        $q = pdo()->prepare('SELECT mid FROM msg_reads WHERE user=? AND day=?');
        $q->execute([$u['id'], $day]);
        $have = $q->fetchAll(PDO::FETCH_COLUMN);
        $left = max(0, (int)cfg('free_read', 2) - count($have));
        foreach ($rd['ids'] as $mid) {
            if ($left <= 0) break;
            $mid = (string)$mid;
            if (in_array($mid, $have, true) || !preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $mid)) continue;
            if (!can_receive_message($u['id'], $mid)) continue;
            pdo()->prepare('INSERT OR IGNORE INTO msg_reads(user,day,mid) VALUES(?,?,?)')->execute([$u['id'], $day, $mid]);
            $left--;
        }
    }
    return $data;
}
function can_receive_message(string $uid, string $mid): bool {
    $m = get_doc('messages', $mid);
    if ($m) {
        $r = get_doc('requests', (string)($m['conv'] ?? ''));
        return $r && in_array($uid, [$r['from'] ?? '', $r['to'] ?? ''], true) && ($m['by'] ?? '') !== $uid;
    }
    $m = get_doc('groupMessages', $mid);
    return $m && is_group_member((string)($m['g'] ?? ''), $uid) && ($m['by'] ?? '') !== $uid;
}
