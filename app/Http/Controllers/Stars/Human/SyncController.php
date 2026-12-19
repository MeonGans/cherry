<?php

namespace App\Http\Controllers\Stars\Human;

use App\Services\Stars\ClassAccess;
use App\Services\Stars\HumanSnapshot;
use App\Services\Stars\HumanSyncService;
use Illuminate\Http\Request;

final class SyncController
{
    public function context(Request $request)
    {
        return HumanSnapshot::context(ClassAccess::extension($request));
    }

    public function sync(Request $request, HumanSyncService $service)
    {
        ClassAccess::extension($request);
        abort_unless($request->isJson(), 422);

        return $service->sync($request);
    }
}
