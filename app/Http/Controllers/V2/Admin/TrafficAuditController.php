<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\ServerMachine;
use App\Services\Traffic\HostTrafficAudit;
use App\Services\Traffic\HostTrafficQuery;
use App\Services\Traffic\TrafficUsageQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TrafficAuditController extends Controller
{
    public function machines(): JsonResponse
    {
        $machines = ServerMachine::query()->orderBy('name')->orderBy('id')->get(['id', 'name']);
        return $this->success($machines)->header('Cache-Control', 'no-store');
    }

    public function summary(int $id, Request $request, HostTrafficQuery $query): JsonResponse
    {
        $params = $request->validate(['window' => ['sometimes', 'required', Rule::in(array_keys(HostTrafficQuery::WINDOWS))]]);
        return $this->success($query->summary($id, $params['window'] ?? '24h'))->header('Cache-Control', 'no-store');
    }

    public function rankings(int $id, Request $request, HostTrafficQuery $query): JsonResponse
    {
        $params = $request->validate([
            'window' => ['sometimes', 'required', Rule::in(array_keys(HostTrafficQuery::WINDOWS))],
            'dimension' => ['required', Rule::in(['unit', 'port', 'peer'])],
        ]);
        return $this->success($query->rankings($id, $params['window'] ?? '24h', $params['dimension']))->header('Cache-Control', 'no-store');
    }

    public function proxy(Request $request, TrafficUsageQuery $query): JsonResponse
    {
        return $this->success($query->get($request->query(), null))->header('Cache-Control', 'no-store');
    }

    public function rotateCredential(int $id, HostTrafficAudit $audit): JsonResponse
    {
        $machine = ServerMachine::query()->findOrFail($id);
        return $this->success(['token' => $audit->rotateCredential($machine)])->header('Cache-Control', 'no-store');
    }

    public function revokeCredential(int $id, HostTrafficAudit $audit): JsonResponse
    {
        $audit->revokeCredential(ServerMachine::query()->findOrFail($id));
        return $this->success(true)->header('Cache-Control', 'no-store');
    }
}
