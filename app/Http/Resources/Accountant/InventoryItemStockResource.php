<?php

namespace App\Http\Resources\Accountant;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One inventory_stocks row, presented as "this catalogue item, at this location".
 *
 * `id` is the CATALOGUE item id, not the stock row id. Every endpoint that names an item
 * — adjustments, supply requests, deliverable claims — takes an item id or its code, and
 * nothing in the API accepts a stock row id, so handing the frontend the stock id as `id`
 * would hand it a number it can never use. The row's own id rides along as `stock_id` for
 * tracing a discrepancy back to the row that held it.
 *
 * `status` comes from InventoryStock::getStatusAttribute(). Recomputing it here would be
 * a second derivation of the same rule, free to drift from the one the reconciliation
 * view uses.
 *
 * Keys are snake_case: the contract is camelCase, and the standing project instruction
 * that overrides it was already applied across every Phase 1 Accountant resource.
 */
class InventoryItemStockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $item = $this->item;

        return [
            'id' => $this->inventory_item_id,
            'stock_id' => $this->id,
            'code' => $item?->code,
            'title' => $item?->title,
            'category' => $item?->category,
            'branch_id' => $this->branch_id,
            'quantity' => (int) $this->quantity,
            'min_quantity' => (int) $this->min_quantity,
            'status' => $this->status->value,
            'unit_cost_usd' => $item !== null ? (float) $item->unit_cost_usd : null,
            // Nullable in the catalogue — two seeded items have no student price — and
            // cast only when set, so "free" and "not for sale" stay distinguishable.
            'unit_price_usd' => $item?->unit_price_usd !== null ? (float) $item->unit_price_usd : null,
            'is_returnable' => (bool) $item?->is_returnable,
        ];
    }
}
