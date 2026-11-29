<?php

namespace App\Models;

use App\Enums\FestivalAdmissionDeliveryMode;
use App\Enums\FestivalTicketOrderStatus;
use Database\Factories\FestivalAdmissionTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['account_id', 'festival_edition_id', 'delivery_mode', 'festival_online_stream_id', 'name', 'description', 'inventory', 'price_cents', 'early_bird_price_cents', 'early_bird_ends_at', 'early_bird_quota', 'sales_starts_at', 'sales_ends_at', 'max_per_order', 'is_active', 'sort_order', 'is_assigned_seating'])]
class FestivalAdmissionType extends Model
{
    /** @use HasFactory<FestivalAdmissionTypeFactory> */
    use HasFactory;

    protected $attributes = ['delivery_mode' => 'venue', 'max_per_order' => 10, 'is_active' => true, 'sort_order' => 0, 'is_assigned_seating' => false];

    protected function casts(): array
    {
        return [
            'is_assigned_seating' => 'boolean',
            'delivery_mode' => FestivalAdmissionDeliveryMode::class,
            'inventory' => 'integer',
            'price_cents' => 'integer',
            'early_bird_price_cents' => 'integer',
            'early_bird_ends_at' => 'datetime',
            'early_bird_quota' => 'integer',
            'sales_starts_at' => 'datetime',
            'sales_ends_at' => 'datetime',
            'max_per_order' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeAvailableForSale(Builder $query): Builder
    {
        return $query
            ->whereHas('edition', fn (Builder $edition) => $edition->ticketSalesOpen())
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->where('is_assigned_seating', false)
                ->orWhere(fn (Builder $assigned) => $assigned
                    ->where('is_assigned_seating', true)
                    ->where('inventory', '>', 0)
                    ->whereHas('edition', fn (Builder $edition) => $edition
                        ->where('assigned_seating_enabled', true)->whereNotNull('seating_floors'))))
            ->where(fn (Builder $query) => $query
                ->where('delivery_mode', FestivalAdmissionDeliveryMode::Venue->value)
                ->orWhereHas('onlineStream', fn (Builder $stream) => $stream->where('is_enabled', true)))
            ->where(fn (Builder $query) => $query->whereNull('sales_starts_at')->orWhere('sales_starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('sales_ends_at')->orWhere('sales_ends_at', '>=', now()));
    }

    public function saleIsOpen(): bool
    {
        return $this->is_active
            && ($this->delivery_mode === FestivalAdmissionDeliveryMode::Venue || $this->onlineStream?->is_enabled)
            && (! $this->sales_starts_at || $this->sales_starts_at->isPast())
            && (! $this->sales_ends_at || $this->sales_ends_at->isFuture());
    }

    public function soldOrHeldQuantity(?string $excludingHoldKey = null): int
    {
        $ordered = (int) $this->orderItems()->whereHas('order', fn (Builder $query) => $query->countsAgainstInventory())->sum('quantity');

        return $ordered + ($this->is_assigned_seating
            ? $this->seats()->where('hold_expires_at', '>', now())
                ->when($excludingHoldKey !== null, fn (Builder $query) => $query->where('hold_key', '!=', $excludingHoldKey))
                ->count()
            : 0);
    }

    public function remainingQuantity(?string $excludingHoldKey = null): int
    {
        return max(0, $this->inventory - $this->soldOrHeldQuantity($excludingHoldKey));
    }

    /** @return array{price_cents: int, tier: string} */
    public function currentPrice(int $quantity = 1): array
    {
        $earlySold = (int) $this->orderItems()
            ->where('price_tier', 'early_bird')
            ->whereHas('order', fn ($query) => $query->whereIn('status', [FestivalTicketOrderStatus::Pending->value, FestivalTicketOrderStatus::Paid->value])->where(fn ($query) => $query->where('status', '!=', FestivalTicketOrderStatus::Pending->value)->orWhere('expires_at', '>', now())))
            ->sum('quantity');
        $earlyAvailable = $this->early_bird_price_cents !== null
            && (! $this->early_bird_ends_at || $this->early_bird_ends_at->isFuture())
            && ($this->early_bird_quota === null || $earlySold + $quantity <= $this->early_bird_quota);

        return $earlyAvailable
            ? ['price_cents' => $this->early_bird_price_cents, 'tier' => 'early_bird']
            : ['price_cents' => $this->price_cents, 'tier' => 'regular'];
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(FestivalEdition::class, 'festival_edition_id');
    }

    public function festivalEdition(): BelongsTo
    {
        return $this->edition();
    }

    public function seats(): HasMany
    {
        return $this->hasMany(FestivalSeat::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(FestivalTicketOrderItem::class);
    }

    public function promoCodes(): BelongsToMany
    {
        return $this->belongsToMany(FestivalPromoCode::class);
    }

    public function onlineStream(): BelongsTo
    {
        return $this->belongsTo(FestivalOnlineStream::class, 'festival_online_stream_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(FestivalTicket::class);
    }

    public function hasPurchaseHistory(): bool
    {
        return $this->orderItems()->exists();
    }

    public function hasLockedPurchaseHistory(): bool
    {
        return $this->orderItems()
            ->whereHas('order', fn ($query) => $query->whereIn('status', [
                FestivalTicketOrderStatus::Paid->value,
                FestivalTicketOrderStatus::PaidRequiresRefund->value,
                FestivalTicketOrderStatus::Refunded->value,
            ]))
            ->exists();
    }
}
