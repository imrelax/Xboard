<?php

namespace App\Listeners\Octane;

use App\Services\Plugin\HookManager;

class ResetPluginHooks
{
    public function handle($event): void
    {
        HookManager::reset();
    }
}
