<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Server\TrafficAuditController;
use Illuminate\Contracts\Routing\Registrar;

class TrafficAuditRoute
{
    public function map(Registrar $router): void
    {
        $router->post('/traffic-audit/ingest', [TrafficAuditController::class, 'store'])
            ->middleware('throttle:120,1');
    }
}
