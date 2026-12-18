<?php

namespace Tests\Concerns;

/**
 * Doctor, System status and the overview of startup services read the status file of the services supervisor. No
 * test reads the live file of the dev instance, whose supervisor may be older or newer than the code under test: the
 * file points to an empty temporary path (a test that runs the supervisor points it elsewhere itself).
 */
trait IsolatesServicesStatus
{
    protected function setUpIsolatesServicesStatus(): void
    {
        @unlink(self::isolatedServicesStatus());
        config(['contexico.services.status_file' => self::isolatedServicesStatus()]);
    }

    protected function tearDownIsolatesServicesStatus(): void
    {
        @unlink(self::isolatedServicesStatus());
    }

    private static function isolatedServicesStatus(): string
    {
        return sys_get_temp_dir().'/contexico-test-services-status-'.getmypid().'.json';
    }
}
