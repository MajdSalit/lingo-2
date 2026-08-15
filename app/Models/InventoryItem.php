<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

/**
 * A catalogue entry. One institute-wide list; the per-location quantities live in
 * `inventory_stocks`.
 *
 * No BelongsToBranch anywhere in this subsystem (spec §2.2): logistics is cross-branch by
 * nature — an approver at the main warehouse actions a request raised by Damascus, and a
 * shipment has two branches — so branch predicates are written by hand instead.
 */
class InventoryItem extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code', 'title', 'category', 'unit_cost_usd', 'unit_price_usd',
        'is_returnable', 'is_active',
    ];

    protected $casts = [
        'unit_cost_usd' => 'decimal:2',
        'unit_price_usd' => 'decimal:2',
        'is_returnable' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * The catalogue row an `itemId` parameter names — an integer primary key or the human
     * SKU held in `code` (spec §2.6), because the frontend was written against a mock
     * whose ids are strings like 'MN-BK-101'.
     *
     * This lives on the model rather than in a service because both InventoryService and
     * ShipmentService need it and the two deliberately do not depend on each other (spec
     * §5 — injecting one into the other creates a decorator cycle). It briefly existed as
     * a private copy in each, which is exactly how an id-or-code resolver drifts.
     *
     * A digits-only reference is tried as an id first and then as a code, so a catalogue
     * that one day carries a purely numeric SKU still resolves. The failure is 422 rather
     * than 404 because the value arrives in a request body, alongside the other fields
     * that report their problems that way; $field names the key it arrived under.
     *
     * @throws ValidationException
     */
    public static function resolve(int|string $ref, string $field = 'itemId'): self
    {
        $item = null;

        if (is_int($ref) || ctype_digit((string) $ref)) {
            $item = static::find((int) $ref);
        }

        $item ??= static::where('code', (string) $ref)->first();

        if (! $item) {
            throw ValidationException::withMessages([
                $field => "No inventory item matches \"{$ref}\".",
            ]);
        }

        return $item;
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(InventoryAdjustment::class);
    }

    public function supplyRequests(): HasMany
    {
        return $this->hasMany(InventorySupplyRequest::class);
    }

    public function shipmentItems(): HasMany
    {
        return $this->hasMany(ShipmentItem::class);
    }

    public function physicalCounts(): HasMany
    {
        return $this->hasMany(InventoryPhysicalCount::class);
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(StudentDeliverable::class);
    }
}
