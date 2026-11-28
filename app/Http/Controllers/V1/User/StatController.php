<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\TrafficLogResource;
use App\Models\StatUser;
use App\Services\Traffic\TrafficUsageQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StatController extends Controller
{
    public function getTrafficLog(Request $request)
    {
        $startDate = now()->startOfMonth()->timestamp;
        $records = StatUser::query()
            ->where('user_id', $request->user()->id)
            ->where('record_at', '>=', $startDate)
            ->orderBy('record_at', 'DESC')
            ->get();

        $data = TrafficLogResource::collection(collect($records));
        return $this->success($data);
    }

    public function trafficUsage(Request $request, TrafficUsageQuery $query): JsonResponse
    {
        $userId = (int) Auth::guard('sanctum')->id();
        abort_unless($userId > 0, 403);
        return $this->success($query->get($request->query(), $userId))->header('Cache-Control', 'no-store');
    }
}
