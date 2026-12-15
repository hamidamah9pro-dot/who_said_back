<?php
require __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . env('FRONT_ORIGIN'));
header('Access-Control-Allow-Headers: Content-Type, X-Player-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

const MAX_QUESTION_LEN = 200;
const MAX_QUESTIONS_PER_PLAYER = 30; // simple garde-fou, pas une limite de jeu
const MIN_PLAYERS = 2;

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

// Clôt le vote d'une question et attribue les points : +1 à chaque joueur
// qui a voté pour la personne la plus désignée (ex æquo : tous les premiers comptent).
// Idempotent : sans effet si la question est déjà révélée.
function reveal(string $questionId): void {
    $done = q('update questions set revealed_at=now() where id=? and revealed_at is null returning id', [$questionId])->fetchColumn();
    if (!$done) return;
    $counts = [];
    foreach (q('select voted_id, count(*) as c from votes where question_id=? group by voted_id', [$questionId])->fetchAll() as $r) {
        $counts[$r['voted_id']] = (int)$r['c'];
    }
    if (!$counts) return;
    $max = max($counts);
    foreach ($counts as $votedId => $c) {
        if ($c === $max) q('update players set score=score+1 where id in (select voter_id from votes where question_id=? and voted_id=?)', [$questionId, $votedId]);
    }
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
            $rid = $room['id']; $status = $room['status']; $qid = $room['current_question_id'];
            $phase = fn(string $s) => need($status === $s, "Action impossible à cette étape.", 409);
            $hostOnly = fn() => need($host, "Réservé à l'hôte.", 403);
            $pickNext = fn() => q('select id from questions where room_id=? and played_at is null order by random() limit 1', [$rid])->fetchColumn() ?: null;
            $out = ['ok' => true];

            switch ($action) {
                case 'game_state':
                    q('update players set last_seen=now() where id=?', [$me['id']]);
                    $players = q("select p.id, p.name, p.score, p.last_seen > now() - interval '15 seconds' as online,
                        (select count(*) from questions x where x.author_id=p.id)::int as questions,
                        exists(select 1 from votes v where v.question_id=? and v.voter_id=p.id) as voted
                        from players p where p.room_id=? order by p.score desc, p.name", [$qid, $rid])->fetchAll();
                    $questionsTotal = (int)q('select count(*) from questions where room_id=?', [$rid])->fetchColumn();
                    // chacun ne voit que ses propres questions : l'auteur n'est jamais révélé aux autres
                    $myQuestions = $status === 'submitting'
                        ? q('select id, content from questions where author_id=? order by created_at', [$me['id']])->fetchAll()
                        : [];
                    $question = null;
                    if ($qid) {
                        $s = q('select content, revealed_at is not null as revealed from questions where id=?', [$qid])->fetch();
                        $votes = q('select voter_id, voted_id from votes where question_id=?', [$qid])->fetchAll();
                        $myVote = null;
                        foreach ($votes as $v) if ($v['voter_id'] === $me['id']) $myVote = $v['voted_id'];
                        $played = (int)q('select count(*) from questions where room_id=? and played_at is not null', [$rid])->fetchColumn();
                        $question = [
                            'id' => $qid, 'content' => $s['content'], 'revealed' => $s['revealed'],
                            'position' => $played + 1, 'total' => $questionsTotal,
                            'my_vote' => $myVote, 'voted_count' => count($votes),
                        ];
                        // les votes des autres ne sont visibles qu'après la révélation
                        if ($s['revealed']) {
                            $counts = [];
                            foreach ($votes as $v) $counts[$v['voted_id']] = ($counts[$v['voted_id']] ?? 0) + 1;
                            arsort($counts);
                            $max = $counts ? max($counts) : 0;
                            $question['results'] = array_map(fn($id, $c) => ['player_id' => $id, 'count' => $c], array_keys($counts), $counts);
                            $question['top_ids'] = array_keys(array_filter($counts, fn($c) => $c === $max));
                            $question['votes'] = $votes;
                        }
                    }
                    $out = compact('code', 'status', 'players', 'question') + [
                        'my_questions' => $myQuestions, 'questions_total' => $questionsTotal,
                        'me' => $me['id'], 'is_host' => $host, 'host_id' => $room['host_id'],
                    ];
                    break;

                case 'start_game':
                    $hostOnly(); $phase('waiting');
                    $n = q("select count(*) from players where room_id=? and last_seen > now() - interval '15 seconds'", [$rid])->fetchColumn();
                    need($n >= MIN_PLAYERS, 'Il faut au moins ' . MIN_PLAYERS . ' joueurs connectés.', 409);
                    q("update rooms set status='submitting' where id=?", [$rid]);
                    break;

                case 'submit_question':
                    $phase('submitting');
                    // le « Qui de nous » est affiché par le front : on retire un éventuel préfixe tapé par le joueur
                    $content = trim((string)preg_replace('/^qui\s+de\s+nous\b\s*/iu', '', $str('content')));
                    need($content !== '' && mb_strlen($content) <= MAX_QUESTION_LEN, 'Question : 1 à ' . MAX_QUESTION_LEN . ' caractères.');
                    need(q('select count(*) from questions where author_id=?', [$me['id']])->fetchColumn() < MAX_QUESTIONS_PER_PLAYER,
                        'Maximum ' . MAX_QUESTIONS_PER_PLAYER . ' questions par joueur.', 409);
                    need(!q('select 1 from questions where room_id=? and lower(content)=lower(?)', [$rid, $content])->fetch(), 'Cette question existe déjà.', 409);
                    $id = q('insert into questions(room_id,author_id,content) values(?,?,?) returning id', [$rid, $me['id'], $content])->fetchColumn();
                    $out = ['ok' => true, 'id' => $id];
                    break;

                case 'delete_question':
                    $phase('submitting');
                    $gone = q('delete from questions where id::text=? and author_id=? returning id', [$str('question_id'), $me['id']])->fetchColumn();
                    need((bool)$gone, 'Question introuvable.', 404);
                    break;

                case 'start_round':
                    $hostOnly(); $phase('submitting');
                    $first = $pickNext();
                    need($first !== null, 'Aucune question soumise.', 409);
                    q("update rooms set status='playing', current_question_id=? where id=?", [$first, $rid]);
                    break;

                case 'vote':
                    $phase('playing');
                    $cur = q('select revealed_at from questions where id=?', [$qid])->fetch();
                    need($cur && $cur['revealed_at'] === null, 'Le vote est clos.', 409);
                    $target = $str('voted_id');
                    need($target !== '' && q('select 1 from players where id::text=? and room_id=?', [$target, $rid])->fetch(), 'Choix invalide.');
                    // on peut changer son vote tant que la question n'est pas révélée
                    q('insert into votes(question_id,voter_id,voted_id) values(?,?,?)
                       on conflict (question_id,voter_id) do update set voted_id=excluded.voted_id', [$qid, $me['id'], $target]);
                    q('update players set last_seen=now() where id=?', [$me['id']]);
                    // révélation automatique quand tous les joueurs connectés ont voté
                    $waiting = q("select count(*) from players p where p.room_id=? and p.last_seen > now() - interval '15 seconds'
                        and not exists(select 1 from votes v where v.question_id=? and v.voter_id=p.id)", [$rid, $qid])->fetchColumn();
                    if ((int)$waiting === 0) reveal($qid);
                    break;

                case 'reveal':
                    // l'hôte force la révélation (ex. un joueur absent ne vote pas)
                    $hostOnly(); $phase('playing');
                    reveal($qid);
                    break;

                case 'next':
                    $hostOnly(); $phase('playing');
                    reveal($qid); // sans effet si déjà révélée
                    q('update questions set played_at=coalesce(played_at,now()) where id=?', [$qid]);
                    $next = $pickNext();
                    if ($next) q('update rooms set current_question_id=? where id=?', [$next, $rid]);
                    else q("update rooms set status='finished', current_question_id=null where id=?", [$rid]);
                    break;

                case 'end_game':
                    $hostOnly();
                    q("update rooms set status='finished', current_question_id=null where id=?", [$rid]);
                    break;

                case 'replay':
                    $hostOnly(); $phase('finished');
                    q('delete from questions where room_id=?', [$rid]); // supprime aussi les votes (cascade)
                    q('update players set score=0 where room_id=?', [$rid]);
                    q("update rooms set status='waiting', current_question_id=null where id=?", [$rid]);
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
