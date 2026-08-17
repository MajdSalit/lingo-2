<?php

namespace App\Http\Resources\Admin;

use App\Models\InventoryItem;
use App\Services\Admin\ReportsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One stocked item in the inventory report (spec §5.3).
 *
 * Two things here are the contract's rather than the schema's. `change` carries an
 * explicit sign — `"+20"`, `"-5"` — because the screen prints it verbatim; `%+d` renders
 * a still month as `"+0"`, which is a real signed zero movement and reads correctly.
 * `status` is the contract's Available/Low Stock/Out of Stock vocabulary against a fixed
 * threshold, deliberately not InventoryStock::getStatusAttribute(), which answers the
 * Accountant's in_stock/low_stock/out_of_stock against each row's own min_quantity.
 */
class InventoryReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var InventoryItem|null $item */
        $item = $this->resource['item'];
        $quantity = (int) $this->resource['quantity'];

        return [
            'itemId' => $item?->id,
            'itemCode' => $item?->code,
            'itemName' => $item?->title,
            'category' => $item?->category,
            'quantity' => $quantity,
            'change' => sprintf('%+d', (int) $this->resource['change']),
            'status' => $this->status($quantity),
        ];
    }

    private function status(int $quantity): string
    {
        return match (true) {
            $quantity <= 0 => 'Out of Stock',
            $quantity <= ReportsService::LOW_STOCK_THRESHOLD => 'Low Stock',
            default => 'Available',
        };
    }
}
