<?php

namespace App\Jobs;

use App\Monitoring\BatchMonitorRunner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunAllChecksJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return 'radar:run-all';
    }

    public function handle(BatchMonitorRunner $runner): void
    {
        $runner->runAll(async: false);
    }
}
