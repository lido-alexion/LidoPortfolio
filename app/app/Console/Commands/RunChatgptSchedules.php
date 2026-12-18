<?php

namespace App\Console\Commands;

use App\Services\ChatgptSupervisorService;
use Illuminate\Console\Command;
use Throwable;

class RunChatgptSchedules extends Command
{
    protected $signature = 'stox:chatgpt-schedules';
    protected $description = 'Process due owner-scoped ChatGPT browser schedules';

    public function handle(ChatgptSupervisorService $service): int
    {
        if (! $service->configured()) return self::SUCCESS;
        $failed = false;
        for ($i = 0; $i < 5; $i++) {
            $run = $service->claim();
            if (! $run) break;
            try {
                $result = $service->companion('/run', $run, 120);
                $service->finish($run, $result);
            } catch (Throwable $e) {
                // The marker remains uncertain: the browser may have clicked Send.
                $this->error('ChatGPT run '.$run['run_id'].' requires reconciliation: '.$e->getMessage());
                $failed = true;
                break;
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
