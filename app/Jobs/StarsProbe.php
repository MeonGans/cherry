<?php

namespace App\Jobs;

use App\Services\Stars\StarsClock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;

final class StarsProbe implements ShouldQueue
{
    use Dispatchable,Queueable;

    public function __construct(public string $identifier)
    {
    }

    public function handle(): void
    {
        Cache::forever('stars.probe', ['id' => $this->identifier, 'processed_at' => StarsClock::now()->toIso8601String()]);
    }
}
