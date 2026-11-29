<?php

namespace App\Actions\Festivals;

use App\Enums\FestivalTicketOrderStatus;
use App\Models\FestivalEdition;
use App\Models\FestivalSeat;
use App\Models\FestivalTicketOrder;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Support\Festivals\FestivalPaymentService;
use App\Support\Festivals\FestivalSeatReservations;
use App\Support\Payments\MonopayGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReleaseFestivalSeatHold
{
    public function __construct(
        private readonly FestivalSeatReservations $reservations,
        private readonly FestivalActivityRecorder $activity,
        private readonly MonopayGateway $monopay,
        private readonly FestivalPaymentService $payments,
    ) {}

    public function execute(FestivalEdition $edition, FestivalSeat $seat, User $actor, string $token, string $reason): void
    {
        $order = DB::transaction(function () use ($edition, $seat, $actor, $token, $reason): ?FestivalTicketOrder {
            $edition = FestivalEdition::query()->where('account_id', $edition->account_id)->lockForUpdate()->findOrFail($edition->id);
            abort_unless($seat->account_id === $edition->account_id && $seat->festival_edition_id === $edition->id, 404);
            $orders = $edition->ticketOrders()->where('account_id', $edition->account_id)
                ->whereHas('orderSeats', fn ($links) => $links->where('festival_seat_id', $seat->id))
                ->where(fn ($query) => $query->where('status', FestivalTicketOrderStatus::Paid->value)
                    ->orWhere(fn ($pending) => $pending->where('status', FestivalTicketOrderStatus::Pending->value)->where('expires_at', '>', now())))
                ->orderBy('id')->lockForUpdate()->get();
            $seat = $edition->seats()->where('account_id', $edition->account_id)->lockForUpdate()->findOrFail($seat->id);
            $order = $orders->first();
            if ($seat->is_blocked || $orders->count() > 1 || $order?->status === FestivalTicketOrderStatus::Paid
                || (! $order && ! $seat->hold_expires_at?->isFuture())
                || ! hash_equals($this->reservations->releaseToken($seat, $order), $token)) {
                $this->reject('changed');
            }

            if (! $order) {
                $seat->update(['hold_key' => null, 'hold_expires_at' => null]);
                $this->activity->record($seat, 'seat.hold_released', $edition, $actor, ['reason' => $reason]);

                return null;
            }

            if (filled($order->gateway_invoice_id) || filled(data_get($order->gateway_checkout_payload, 'response.invoiceId'))) {
                return $order;
            }
            if ($order->payment_expires_at !== null || filled($order->gateway_checkout_payload) || filled($order->gateway_status)) {
                $this->reject('payment_pending');
            }

            $order->update(['status' => FestivalTicketOrderStatus::Cancelled, 'expires_at' => now()]);
            $this->activity->record($order, 'seat.hold_released', $edition, $actor, ['reason' => $reason]);

            return null;
        }, 3);

        if (! $order) {
            return;
        }

        $invoiceId = $order->gateway_invoice_id ?: data_get($order->gateway_checkout_payload, 'response.invoiceId');
        $setting = IntegrationSetting::forAccount($edition->account)->where('provider', 'monopay')->where('is_enabled', true)->first();
        if ($order->provider !== 'monopay' || ! $setting) {
            $this->reject('bank_unavailable');
        }
        try {
            $callback = $this->monopay->invoiceStatus($invoiceId, $setting);
        } catch (Throwable $exception) {
            report($exception);
            $this->reject('bank_unavailable');
        }
        if ($callback->gatewayInvoiceId !== $invoiceId || $callback->orderId !== $order->order_id
            || $callback->amountCents !== $order->amount_cents || $callback->currency === null
            || strtoupper($callback->currency) !== strtoupper($order->currency)) {
            $this->reject('bank_unavailable');
        }

        // Persist the bank result even when release is refused because payment succeeded.
        $completed = $this->payments->completeOrder($order, $callback);
        if (! in_array($completed->status, [FestivalTicketOrderStatus::Failed, FestivalTicketOrderStatus::Cancelled, FestivalTicketOrderStatus::Expired], true)) {
            $this->reject($completed->status === FestivalTicketOrderStatus::Pending ? 'payment_pending' : 'paid');
        }
        $this->activity->record($completed, 'seat.hold_released', $edition, $actor, ['reason' => $reason, 'gateway_status' => $completed->gateway_status]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['reservation_token' => __('app.festival_seat_release.'.$message)]);
    }
}
