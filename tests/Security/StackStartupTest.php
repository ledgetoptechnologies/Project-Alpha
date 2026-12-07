<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** An unhealthy web container must not keep worker and cron from ever starting. */
final class StackStartupTest extends TestCase
{
    private function service(string $compose, string $name): string
    {
        self::assertSame(1, preg_match('/^  ' . $name . ':\n(.*?)(?=^  [a-z]+:\n|\z)/ms', $compose, $match), "Missing service $name");
        return $match[1];
    }

    public function testWorkerAndCronDoNotWaitForWebHealth(): void
    {
        $compose = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/docker-compose.yml'));
        foreach (['worker', 'cron'] as $name) {
            $service = $this->service($compose, $name);
            self::assertMatchesRegularExpression('/migrate:\n\s+condition: service_completed_successfully/', $service);
            self::assertMatchesRegularExpression('/web:\n\s+condition: service_started/', $service);
        }
        $web = $this->service($compose, 'web');
        self::assertStringContainsString('timeout: 10s', $web);
        self::assertStringContainsString('start_period: 60s', $web);

        $template = (string)file_get_contents(dirname(__DIR__, 2) . '/deploy/truenas/ix-dev/community/project-alpha/templates/docker-compose.yaml');
        self::assertStringNotContainsString("web_container_name, 'service_healthy'", $template);
    }

    public function testDatabaseHealthWaitsLongEnoughForASlowStart(): void
    {
        // Production databases have taken about 4 minutes to accept connections; migrate must not give up first.
        $dockerfile = (string)file_get_contents(dirname(__DIR__, 2) . '/Dockerfile');
        self::assertSame(1, preg_match('/HEALTHCHECK[^\n]*--start-period=(\d+)s[^\n]*\s+CMD \["\/usr\/local\/bin\/pa-mysql-healthcheck\.sh"\]/', $dockerfile, $match));
        self::assertGreaterThanOrEqual(600, (int)$match[1]);
    }
}
