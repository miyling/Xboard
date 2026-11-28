<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Services\Traffic\HostTrafficAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrafficAuditController extends Controller
{
    public function store(Request $request, HostTrafficAudit $audit): JsonResponse
    {
        abort_unless($request->isJson(), 415, '需要 JSON 数据');
        $content = $request->getContent();
        abort_if(strlen($content) > 131072, 413, '采集快照过大');
        $receipt = $audit->ingest($request->bearerToken(), $content);

        return $this->success($receipt)->header('Cache-Control', 'no-store');
    }
}
