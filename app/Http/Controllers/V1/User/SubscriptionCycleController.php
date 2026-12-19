<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PlanService;
use App\Services\SubscriptionCycleService;
use Illuminate\Http\Request;

final class SubscriptionCycleController extends Controller
{
    public function preview(Request $request, SubscriptionCycleService $cycles)
    {
        $input = $request->validate([
            'plan_id' => 'required_with:period|integer',
            'period' => 'required_with:plan_id|string|max:32',
        ]);
        $user = User::with('plan')->findOrFail($request->user()->id);
        $period = isset($input['period']) ? PlanService::getPeriodKey($input['period']) : null;
        $data = $period && (int) $input['plan_id'] !== (int) $user->plan_id
            ? ['eligible' => false] : $cycles->preview($user, $period);
        return $this->success($data + $cycles->previewPolicy())->header('Cache-Control', 'private, no-store');
    }

    public function advance(Request $request, SubscriptionCycleService $cycles)
    {
        $input = $request->validate(['confirmation' => 'required|string|max:4096']);
        return $this->success($cycles->advance($request->user()->id, $input['confirmation']));
    }
}
