<?php
declare(strict_types=1);

namespace App\Test\TestCase;

use Cake\TestSuite\TestCase;

/**
 * The Railway deployment (DEPLOYMENT.md §2, §5, §6). No config file: every
 * service setting lives in the Railway dashboard and is listed in
 * DEPLOYMENT.md "Service settings"; the repository supplies the Dockerfile and
 * the entrypoint, which the API and the `retention` cron service share.
 */
class DeploymentConfigTest extends TestCase
{
    private function jobBranch(): string
    {
        $entrypoint = (string)file_get_contents(ROOT . DS . 'docker' . DS . 'entrypoint.sh');
        $start = strpos($entrypoint, 'if [ "${STAYVANTA_JOB:-}" = "retention" ]; then');
        $this->assertNotFalse($start, 'the job branch exists');
        $end = strpos($entrypoint, "\nfi\n", $start);
        $this->assertNotFalse($end);
        $migrate = strpos($entrypoint, 'migrations migrate');
        $this->assertNotFalse($migrate);
        $this->assertLessThan($migrate, $end, 'the job exits before any migration or web server');

        return substr($entrypoint, $start, $end - $start);
    }

    public function testNoRailwayConfigFileIsLeft(): void
    {
        // Railway lets a file's values override the dashboard, so a file
        // added back would silently undo the documented settings.
        foreach ([ROOT, dirname(ROOT)] as $dir) {
            foreach (['railway.json', 'railway.toml', 'railway.retention.json', '.railway'] as $file) {
                $this->assertFileDoesNotExist($dir . DS . $file);
            }
        }
    }

    public function testTheImageNeedsNoConfigFile(): void
    {
        // Railway finds `Dockerfile` at the service's Root Directory
        // (`backend`); the entrypoint is the only start command.
        $dockerfile = (string)file_get_contents(ROOT . DS . 'Dockerfile');
        $this->assertStringContainsString('ENTRYPOINT ["entrypoint.sh"]', $dockerfile);
    }

    public function testTheDashboardSettingsAreDocumented(): void
    {
        $doc = (string)file_get_contents(dirname(ROOT) . DS . 'DEPLOYMENT.md');
        $this->assertStringContainsString('### Service settings (Railway dashboard', $doc);
        $rows = [
            '| Source → Branch | `main` | `production` | `main` | `production` |',
            '| Source → Root Directory | `backend` | `backend` | `backend` | `backend` |',
            '| Deploy → Restart Policy | On Failure, 10 retries | On Failure, 10 retries | **Never** | **Never** |',
            '| Deploy → Cron Schedule | empty | empty | `0 19 * * *` | `0 19 * * *` |',
        ];
        foreach ($rows as $row) {
            $this->assertStringContainsString($row, $doc);
        }
    }

    /**
     * SF-2026-003 (G5, P6): the access log records method, path and protocol,
     * never the query string, so no guest value in a URL reaches Railway's
     * log storage. `%r` is the whole request line and `%q` the query string.
     */
    public function testTheAccessLogNeverRecordsAQueryString(): void
    {
        $vhost = (string)file_get_contents(ROOT . DS . 'docker' . DS . '000-default.conf');
        $this->assertNotSame('', $vhost, 'docker/000-default.conf is missing');

        preg_match_all('/^\s*LogFormat\s+"((?:[^"\\\\]|\\\\.)*)"\s+(\S+)/m', $vhost, $formats, PREG_SET_ORDER);
        $this->assertNotEmpty($formats, 'the access log format is defined here');
        foreach ($formats as [, $format, $name]) {
            $this->assertStringNotContainsString('%r', $format, "$name logs the request line");
            $this->assertStringNotContainsString('%q', $format, "$name logs the query string");
            $this->assertStringContainsString('%m %U %H', $format, "$name logs method, path and protocol");
        }

        $names = array_column($formats, 2);
        preg_match_all('/^\s*(CustomLog|TransferLog)\s+(\S+)(?:\s+(\S+))?/m', $vhost, $logs, PREG_SET_ORDER);
        $this->assertNotEmpty($logs);
        foreach ($logs as [$line, $directive, , $format]) {
            $this->assertSame('CustomLog', $directive, 'TransferLog uses the default format, which includes %r');
            $this->assertContains($format, $names, "\"$line\" must use a format defined above");
        }
    }

    public function testTheJobBranchWaitsForTheDatabaseThenRunsOnlyTheRoutine(): void
    {
        $job = $this->jobBranch();
        $wait = strpos($job, 'php bin/cake.php db_wait --timeout 90 --interval 3 || exit 1');
        $run = strpos($job, 'exec php bin/cake.php retention');
        $this->assertNotFalse($wait, 'the job waits 90 s for the database and stops when it never answers');
        $this->assertNotFalse($run);
        $this->assertLessThan($run, $wait, 'the wait comes first');
        $this->assertSame(1, substr_count($job, 'bin/cake.php retention'), 'the routine runs once');
        $this->assertStringNotContainsString('|| true', $job, 'never run the routine without a database');
        $this->assertStringNotContainsString('--dry-run', $job);
    }
}
