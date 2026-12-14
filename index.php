<?php
require __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . env('FRONT_ORIGIN'));
header('Access-Control-Allow-Headers: Content-Type, X-Player-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

class Fail extends Exception {}
function need(bool $ok, string $msg, int $status = 400): void { if (!$ok) throw new Fail($msg, $status); }

$action = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '.php');
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$str = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';

function addPlayer(string $roomId, string $name): array {
    need(mb_strlen($name) >= 1 && mb_strlen($name) <= 20, 'Pseudo : 1 à 20 caractères.');
    need(!q('select 1 from players where room_id=? and lower(name)=lower(?)', [$roomId, $name])->fetch(), 'Pseudo déjà pris.', 409);
    $token = bin2hex(random_bytes(32));
    $id = q('insert into players(room_id,name,token_hash) values(?,?,?) returning id', [$roomId, $name, hash('sha256', $token)])->fetchColumn();
    return [$id, $token];
}

try {
    db()->beginTransaction();

    if ($action === 'create_room') {
        $code = '';
        for ($i = 0; $i < 5; $i++) $code .= 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[random_int(0, 30)];
        $roomId = q('insert into rooms(code) values(?) returning id', [$code])->fetchColumn();
        [$id, $token] = addPlayer($roomId, $str('name'));
        q('update rooms set host_id=? where id=?', [$id, $roomId]);
        $out = compact('code', 'token');
    } else {
        $code = strtoupper($action === 'game_state' ? (string)($_GET['code'] ?? '') : $str('code'));
        // FOR UPDATE : sérialise les actions concurrentes d'un même salon
        $lock = $action === 'game_state' ? '' : ' for update';
        $room = q("select * from rooms where code=?$lock", [$code])->fetch();
        need((bool)$room, 'Salon introuvable.', 404);

        if ($action === 'join_room') {
            need($room['status'] === 'waiting', 'La partie a déjà commencé.', 409);
            need(q('select count(*) from players where room_id=?', [$room['id']])->fetchColumn() < 12, 'Salon complet.', 409);
            [, $token] = addPlayer($room['id'], $str('name'));
            $out = compact('code', 'token');
        } else {
            $me = q('select * from players where token_hash=? and room_id=?',
                [hash('sha256', $_SERVER['HTTP_X_PLAYER_TOKEN'] ?? ''), $room['id']])->fetch();
            need((bool)$me, 'Session invalide.', 401);
            $host = $me['id'] === $room['host_id'];
            $rid = $room['id']; $round = $room['round']; $status = $room['status'];
            $phase = fn(string $s) => need($status === $s, "Action impossible à cette étape.", 409);
            $hostOnly = fn() => need($host, "Réservé à l'hôte.", 403);
            $pickNext = fn() => q('select id from secrets where room_id=? and round=? and played_at is null order by random() limit 1', [$rid, $round])->fetchColumn() ?: null;
            $out = ['ok' => true];

            switch ($action) {
                case 'game_state':
                    q('update players set last_seen=now() where id=?', [$me['id']]);
                    $players = q("select p.id, p.name, p.score, p.last_seen > now() - interval '15 seconds' as online,
                        exists(select 1 from secrets s where s.author_id=p.id and s.round=?) as submitted
                        from players p where p.room_id=? order by p.score desc, p.name", [$round, $rid])->fetchAll();
                    $secret = null;
                    if ($room['current_secret_id']) {
                        $s = q('select s.content, s.target_id, s.author_id, g.is_correct, g.secret_id as done
                            from secrets s left join guesses g on g.secret_id=s.id where s.id=?', [$room['current_secret_id']])->fetch();
                        $secret = [
                            'content' => $s['content'], 'target_id' => $s['target_id'],
                            'resolved' => $s['done'] !== null, 'correct' => $s['is_correct'],
                            // l'auteur n'est révélé QUE si la cible a trouvé
                            'author_id' => $s['is_correct'] ? $s['author_id'] : null,
                        ];
                    }
                    $out = compact('code', 'status', 'round', 'players', 'secret') + ['me' => $me['id'], 'is_host' => $host, 'host_id' => $room['host_id']];
                    break;
                case 'start_game':
                    $hostOnly(); $phase('waiting');
                    $n = q("select count(*) from players where room_id=? and last_seen > now() - interval '15 seconds'", [$rid])->fetchColumn();
                    need($n >= 3, 'Il faut au moins 3 joueurs connectés.', 409);
                    q("update rooms set status='submitting' where id=?", [$rid]);
                    break;
                case 'submit_secret':
                    $phase('submitting');
                    $target = $str('target_id'); $content = $str('content');
                    need($content !== '' && mb_strlen($content) <= 280, 'Secret : 1 à 280 caractères.');
                    need($target !== $me['id'] && q('select 1 from players where id::text=? and room_id=?', [$target, $rid])->fetch(), 'Cible invalide.');
                    q('insert into secrets(room_id,round,author_id,target_id,content) values(?,?,?,?,?)
                       on conflict (author_id,round) do update set target_id=excluded.target_id, content=excluded.content',
                       [$rid, $round, $me['id'], $target, $content]);
                    break;
                case 'start_round':
                    $hostOnly(); $phase('submitting');
                    $first = $pickNext();
                    need($first !== null, 'Aucun secret soumis.', 409);
                    q("update rooms set status='playing', current_secret_id=? where id=?", [$first, $rid]);
                    break;
                case 'guess':
                    $phase('playing');
                    $s = q('select * from secrets where id=?', [$room['current_secret_id']])->fetch();
                    need($s && $s['target_id'] === $me['id'], "Ce n'est pas votre tour.", 403);
                    need(!q('select 1 from guesses where secret_id=?', [$s['id']])->fetch(), 'Déjà répondu.', 409);
                    $g = $str('guessed_id') ?: null;
                    need($g === null || ($g !== $me['id'] && q('select 1 from players where id::text=? and room_id=?', [$g, $rid])->fetch()), 'Choix invalide.');
                    $ok = $g === $s['author_id'];
                    q('insert into guesses(secret_id,guessed_id,is_correct) values(?,?,?)', [$s['id'], $g, $ok ? 'true' : 'false']);
                    q('update secrets set played_at=now() where id=?', [$s['id']]);
                    if ($ok) q('update players set score=score+1 where id=?', [$me['id']]);
                    break;
                case 'next':
                    $hostOnly(); $phase('playing');
                    // sert aussi à passer une cible déconnectée
                    q('update secrets set played_at=coalesce(played_at,now()) where id=?', [$room['current_secret_id']]);
                    $next = $pickNext();
                    if ($next) q('update rooms set current_secret_id=? where id=?', [$next, $rid]);
                    else q("update rooms set status='submitting', round=round+1, current_secret_id=null where id=?", [$rid]);
                    break;
                case 'end_game':
                    $hostOnly();
                    q("update rooms set status='finished', current_secret_id=null where id=?", [$rid]);
                    break;
                case 'replay':
                    $hostOnly(); $phase('finished');
                    q('delete from secrets where room_id=?', [$rid]);
                    q('update players set score=0 where room_id=?', [$rid]);
                    q("update rooms set status='waiting', round=1 where id=?", [$rid]);
                    break;
                default:
                    need(false, 'Route inconnue.', 404);
            }
        }
    }
    db()->commit();
    echo json_encode($out);
} catch (Throwable $e) {
    try { if (db()->inTransaction()) db()->rollBack(); } catch (Throwable) {}
    if (!$e instanceof Fail) error_log((string)$e);
    http_response_code($e instanceof Fail ? $e->getCode() : 500);
    echo json_encode(['error' => $e instanceof Fail ? $e->getMessage() : 'Erreur serveur.']);
}
