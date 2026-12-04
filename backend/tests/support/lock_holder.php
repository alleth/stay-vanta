<?php
declare(strict_types=1);

/*
 * The second connection of a race test: a separate process that locks a row,
 * writes what a competing request would write, says so, holds the lock for a
 * while and commits. Job (JSON on stdin): dsn, user, password, hold (seconds),
 * statements ([sql, params] pairs, run in one transaction).
 */
$job = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$pdo = new PDO($job['dsn'], $job['user'], $job['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
foreach ($job['statements'] as [$sql, $params]) {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $statement->closeCursor();
}
fwrite(STDOUT, "locked\n");
fflush(STDOUT);
usleep((int)($job['hold'] * 1000000));
$pdo->commit();
fwrite(STDOUT, "committed\n");
