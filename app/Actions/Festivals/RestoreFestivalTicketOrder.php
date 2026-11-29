<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalAdmissionDeliveryMode;
use App\Enums\FestivalEditionPurchaseStatus;
use App\Enums\FestivalEditionStatus;
use App\Enums\FestivalTicketOrderSource;
use App\Enums\FestivalTicketOrderStatus;
use App\Enums\FestivalTicketStatus;
use App\Models\FestivalAdmissionType;
use App\Models\FestivalEdition;
use App\Models\FestivalTicket;
use App\Models\FestivalTicketOrder;
use App\Models\FestivalTicketOrderItem;
use App\Models\User;
use App\Support\Festivals\FestivalSeatReservations;
use App\Support\Fiscalization\FiscalReceiptService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RestoreFestivalTicketOrder
{
    public function __construct(
        private readonly FestivalSeatReservations $seats,
        private readonly FestivalTicketIssuer $issuer,
        private readonly FestivalActivityRecorder $activity,
        private readonly FiscalReceiptService $fiscalReceipts,
    ) {}

    public function execute(FestivalTicketOrder $order, User $actor): FestivalTicketOrder
    {
        abort_unless($actor->can('manageFestivalFinance', $order->account), 403);
        abort_unless($order->account->enable_festivals, 404);

        $restored = DB::transaction(function () use ($order, $actor): FestivalTicketOrder {
            $edition = FestivalEdition::query()->where('account_id', $order->account_id)->lockForUpdate()->findOrFail($order->festival_edition_id);
            $order = FestivalTicketOrder::query()->with(['items.orderSeats', 'tickets'])->lockForUpdate()->findOrFail($order->id);
            if ($order->status !== FestivalTicketOrderStatus::PaidRequiresRefund || $order->paid_at === null
                || $order->refunded_at !== null || $order->source === FestivalTicketOrderSource::Manual) {
                $this->reject();
            }
            if (! in_array($edition->status, [FestivalEditionStatus::Published, FestivalEditionStatus::InProgress], true)
                || $edition->cancelled_at !== null || ! $edition->ends_at?->isFuture()) {
                $this->reject();
            }

            $purchase = $edition->purchase()->with('package')->lockForUpdate()->first();
            abort_if($purchase?->status === FestivalEditionPurchaseStatus::PaymentReversed, 423, __('app.festival_payment_reversed_readonly'));
            $types = FestivalAdmissionType::query()->where('account_id', $order->account_id)
                ->where('festival_edition_id', $edition->id)->whereKey($order->items->pluck('festival_admission_type_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $seatIds = $order->items->flatMap(fn (FestivalTicketOrderItem $item) => $item->orderSeats->pluck('festival_seat_id'));
            if ($order->items->isEmpty() || $seatIds->count() !== $seatIds->unique()->count()
                || $order->tickets->contains(fn (FestivalTicket $ticket): bool => $ticket->status !== FestivalTicketStatus::Valid)) {
                $this->reject();
            }

            $replacement = $this->replacement($order);
            $excludedOrderIds = array_filter([$order->id, $replacement?->id]);
            foreach ($order->items as $item) {
                $type = $types->get($item->festival_admission_type_id);
                if (! $type || ! $type->is_active || $type->delivery_mode !== FestivalAdmissionDeliveryMode::Venue || $item->quantity < 1) {
                    $this->reject();
                }
                $seatIds = $item->orderSeats->pluck('festival_seat_id')->all();
                if (($type->is_assigned_seating && count($seatIds) !== $item->quantity)
                    || (! $type->is_assigned_seating && $seatIds !== [])) {
                    $this->reject();
                }
                $otherQuantity = (int) FestivalTicketOrderItem::query()
                    ->where('festival_admission_type_id', $type->id)->whereNotIn('festival_ticket_order_id', $excludedOrderIds)
                    ->whereHas('order', fn ($query) => $query->countsAgainstInventory())->sum('quantity');
                $quantity = (int) $order->items->where('festival_admission_type_id', $type->id)->sum('quantity');
                if ($otherQuantity + $this->seats->preholdCount($edition, $type->id) + $quantity > $type->inventory) {
                    throw ValidationException::withMessages(['order' => __('app.festival_admission_sold_out')]);
                }
            }

            if ($purchase) {
                $otherQuantity = (int) FestivalTicketOrderItem::query()->whereNotIn('festival_ticket_order_id', $excludedOrderIds)
                    ->whereHas('order', fn ($query) => $query->where('festival_edition_id', $edition->id)->countsAgainstInventory())->sum('quantity');
                if ($otherQuantity + $this->seats->preholdCount($edition) + $order->items->sum('quantity') > $purchase->package->max_tickets) {
                    throw ValidationException::withMessages(['order' => __('app.festival_ticket_limit_exceeded', ['limit' => $purchase->package->max_tickets])]);
                }
            }

            if ($replacement) {
                $replacement->update(['status' => FestivalTicketOrderStatus::Cancelled]);
            }
            foreach ($order->items as $item) {
                $this->seats->availableForStaff($edition, $item->orderSeats->pluck('festival_seat_id')->all(), $types->get($item->festival_admission_type_id));
            }
            if ($replacement) {
                $ticket = $replacement->tickets()->lockForUpdate()->sole();
                $ticket->update(['festival_ticket_order_id' => $order->id, 'festival_ticket_order_item_id' => $order->items->sole()->id]);
                $this->activity->record($replacement, 'ticket_order.replacement_reconciled', $edition, $actor, [
                    'paid_order_id' => $order->id, 'ticket_id' => $ticket->id,
                ]);
            }

            $failureReason = $order->failure_reason;
            $order->update(['status' => FestivalTicketOrderStatus::Paid, 'failure_reason' => null, 'expires_at' => null]);
            if ($order->tickets()->count() < $order->items->sum('quantity')) {
                $this->issuer->execute($order);
            }
            $this->activity->record($order, 'ticket_order.restored', $edition, $actor, [
                'previous_failure_reason' => $failureReason, 'replacement_order_id' => $replacement?->id,
            ]);

            return $order->refresh();
        }, 3);

        $this->fiscalReceipts->fiscalizeFestivalTicketOrder($restored);

        return $restored;
    }

    private function replacement(FestivalTicketOrder $order): ?FestivalTicketOrder
    {
        if ($order->items->count() !== 1 || $order->items->first()->quantity !== 1
            || $order->tickets->isNotEmpty() || $order->festival_portal_user_id === null
            || $order->items->first()->orderSeats->count() !== 1) {
            return null;
        }
        $item = $order->items->first();
        $seatId = $item->orderSeats->first()->festival_seat_id;
        $candidates = FestivalTicketOrder::query()
            ->where('account_id', $order->account_id)->where('festival_edition_id', $order->festival_edition_id)
            ->where('festival_portal_user_id', $order->festival_portal_user_id)
            ->where('source', FestivalTicketOrderSource::Manual->value)->where('status', FestivalTicketOrderStatus::Paid->value)
            ->where('amount_cents', 0)->whereNull('provider')->whereNull('gateway_invoice_id')->whereNull('gateway_payment_id')
            ->where('subtotal_cents', 0)->where('discount_cents', 0)
            ->whereNull('gateway_status')->whereNull('gateway_checkout_payload')->whereNull('last_callback_payload')
            ->whereNull('refunded_at')->whereDoesntHave('cashEntries')->whereDoesntHave('fiscalReceipts')
            ->whereHas('tickets', fn ($query) => $query->where('festival_seat_id', $seatId))
            ->with(['items.orderSeats'])->orderBy('id')->lockForUpdate()->get();
        if ($candidates->count() !== 1) {
            return null;
        }
        $replacement = $candidates->first();
        $tickets = $replacement->tickets()->orderBy('id')->lockForUpdate()->get();
        $ticket = $tickets->first();
        $replacementItem = $replacement->items->first();
        if ($replacement->items->count() !== 1 || $replacementItem->quantity !== 1 || $tickets->count() !== 1
            || $replacementItem->unit_price_cents !== 0 || $replacementItem->total_cents !== 0
            || $replacementItem->subtotal_cents !== 0 || $replacementItem->discount_cents !== 0 || $replacementItem->final_total_cents !== 0
            || $replacementItem->festival_admission_type_id !== $item->festival_admission_type_id
            || $replacementItem->orderSeats->count() !== 1 || $replacementItem->orderSeats->first()->festival_seat_id !== $seatId
            || $ticket->festival_ticket_order_item_id !== $replacementItem->id
            || $ticket->festival_admission_type_id !== $item->festival_admission_type_id || $ticket->festival_seat_id !== $seatId
            || $ticket->status !== FestivalTicketStatus::Valid || $ticket->automation_key !== null
            || $ticket->festival_participant_id !== null || $ticket->festival_judge_assignment_id !== null) {
            return null;
        }

        return $replacement;
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['order' => __('app.festival_order_restore_unavailable')]);
    }
}
