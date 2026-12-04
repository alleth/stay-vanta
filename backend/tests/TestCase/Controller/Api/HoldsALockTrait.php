<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\Datasource\ConnectionManager;

/**
 * Two-connection race tests: tests/support/lock_holder.php plays the other
 * request.
 */
trait HoldsALockTrait
{
    /**
     * Run `$ours` while a second process holds its uncommitted `$statements`.
     *
     * @param list<array{0: string, 1: list<mixed>}> $statements
     */
    private function whileAnotherHolds(array $statements, callable $ours): void
    {
        $seconds = 2;
        $config = ConnectionManager::get('test')->config();
        $process = proc_open(
            [PHP_BINARY, ROOT . DS . 'tests' . DS . 'support' . DS . 'lock_holder.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        fwrite($pipes[0], (string)json_encode([
            'dsn' => sprintf(
                'mysql:host=%s;port=%d;dbname=%s',
                $config['host'] ?? '127.0.0.1',
                $config['port'] ?? 3306,
                $config['database'],
            ),
            'user' => $config['username'] ?? 'root',
            'password' => $config['password'] ?? '',
            'hold' => $seconds,
            'statements' => $statements,
        ]));
        fclose($pipes[0]);

        $ready = fgets($pipes[1]);
        if ($ready !== "locked\n") {
            $this->fail('The other connection failed: ' . $ready . stream_get_contents($pipes[2]));
        }

        $started = microtime(true);
        try {
            $ours();
        } finally {
            $waited = microtime(true) - $started;
            $done = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        }

        $this->assertSame(0, $exit, (string)$errors);
        $this->assertSame("committed\n", $done);
        $this->assertGreaterThan($seconds / 2, $waited, 'our request waited for the other one');
    }
}
