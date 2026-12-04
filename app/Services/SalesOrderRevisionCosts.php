<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

class SalesOrderRevisionCosts
{
    public function copyIfMissing(SalesOrder $salesOrder, string $userId): int
    {
        return DB::transaction(function () use ($salesOrder, $userId) {
            $target = SalesOrder::query()->whereKey($salesOrder->id)->lockForUpdate()->firstOrFail();
            $quotation = $target->quotation;

            if ($quotation?->relation_type !== 'revision'
                || ! $quotation->source_sales_order_id
                || $target->parent_sales_order_id !== $quotation->source_sales_order_id
                || $target->costs()->exists()) {
                return 0;
            }

            $source = SalesOrder::with('costs')->find($quotation->source_sales_order_id);
            if (! $source || $source->quotation_id !== $quotation->parent_quotation_id || $source->costs->isEmpty()) {
                return 0;
            }

            foreach ($source->costs as $cost) {
                $target->costs()->create([
                    'cost_category_id' => $cost->cost_category_id,
                    'category_name' => $cost->category_name,
                    'description' => $cost->description,
                    'cost_date' => $cost->cost_date,
                    'amount' => $cost->amount,
                    'attachment_path' => $cost->attachment_path,
                ]);
            }

            $totalItemValue = $target->items()->get()->sum(fn ($item) => $item->qty * $item->price);
            $totalCost = $target->costs()->sum('amount');
            $target->update([
                'total_item_value' => $totalItemValue,
                'total_cost' => $totalCost,
                'grand_total' => $totalItemValue + $totalCost,
            ]);

            ActivityLog::create([
                'user_id' => $userId,
                'action' => 'SALES_ORDER_COSTS_COPIED',
                'entity_type' => 'SALES_ORDER',
                'entity_id' => $target->id,
                'description' => "{$source->costs->count()} baris COGS disalin dari {$source->id} ke {$target->id}.",
            ]);

            return $source->costs->count();
        });
    }
}
