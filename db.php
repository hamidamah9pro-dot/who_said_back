<?php
function env(string $key): string {
    static $file = null;
    if ($file === null) {
        $file = [];
        foreach (@file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            if ($l[0] === '#' || !str_contains($l, '=')) continue;
            [$k, $v] = explode('=', $l, 2);
            $file[trim($k)] = trim($v, " \"'");
        }
    }
    return getenv($key) ?: ($file[$key] ?? '');
}
function db(): PDO {
    static $pdo;
    return $pdo ??= new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', env('DB_HOST'), env('DB_PORT'), env('DB_NAME')),
        env('DB_USER'), env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}
function q(string $sql, array $p = []): PDOStatement {
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s;
}
