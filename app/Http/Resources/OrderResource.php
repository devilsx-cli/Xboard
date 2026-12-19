<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Services\OrderService;
use App\Services\PlanService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $effect = $this->pendingRenewalEffect();
        return [
            ...parent::toArray($request),
            'renewal_effect' => $this->when($effect !== null, $effect),
            'period' => PlanService::getLegacyPeriod((string)$this->period),
            'plan' => $this->whenLoaded('plan', fn() => PlanResource::make($this->plan)),
            'payment' => $this->whenLoaded('payment', fn() => $this->payment ? [
                'id' => $this->payment->id,
                'name' => $this->payment->name,
                'payment' => $this->payment->payment,
                'icon' => $this->payment->icon,
            ] : null),
        ];
    }

    /** Display the saved choice, never the confirmation or the buyer snapshot. */
    private function pendingRenewalEffect(): ?string
    {
        if ((int) $this->status !== Order::STATUS_PENDING || (int) $this->type !== Order::TYPE_RENEWAL
            || !isset(OrderService::STR_TO_TIME[PlanService::getPeriodKey((string) $this->period)])) {
            return null;
        }

        $terms = $this->cycle_terms;
        if (($terms['mode'] ?? null) === 'restart') {
            return 'restart';
        }
        // Legacy orders without saved terms follow the current setting at payment.
        $reset = $terms['reset_on_extend'] ?? ((int) admin_setting('renew_order_event_id', 0) === 1);
        return $reset ? 'reset' : 'extend';
    }
}
