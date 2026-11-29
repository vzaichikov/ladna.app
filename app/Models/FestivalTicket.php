<?php

namespace App\Models;

use App\Enums\FestivalTicketStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['account_id', 'festival_edition_id', 'festival_ticket_order_id', 'festival_ticket_order_item_id', 'festival_admission_type_id', 'holder_name', 'festival_participant_id', 'festival_judge_assignment_id', 'automation_key', 'code', 'token_encrypted', 'token_hash', 'status', 'is_checked_in', 'checked_in_at', 'voided_by', 'voided_at', 'void_reason', 'festival_seat_id'])]
#[Hidden(['token_encrypted', 'token_hash'])]
class FestivalTicket extends Model
{
    protected $attributes = ['status' => 'valid', 'is_checked_in' => false];

    protected function casts(): array
    {
        return ['token_encrypted' => 'encrypted', 'status' => FestivalTicketStatus::class, 'is_checked_in' => 'boolean', 'checked_in_at' => 'datetime', 'voided_at' => 'datetime', 'last_stream_connected_at' => 'datetime'];
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(FestivalEdition::class, 'festival_edition_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(FestivalTicketOrder::class, 'festival_ticket_order_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(FestivalTicketOrderItem::class, 'festival_ticket_order_item_id');
    }

    public function seat(): BelongsTo
    {
        return $this->belongsTo(FestivalSeat::class, 'festival_seat_id');
    }

    public function admissionType(): BelongsTo
    {
        return $this->belongsTo(FestivalAdmissionType::class, 'festival_admission_type_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(FestivalParticipant::class, 'festival_participant_id');
    }

    public function judgeAssignment(): BelongsTo
    {
        return $this->belongsTo(FestivalJudgeAssignment::class, 'festival_judge_assignment_id');
    }

    public function scans(): HasMany
    {
        return $this->hasMany(FestivalTicketScan::class);
    }

    public function streamEntitlement(): HasOne
    {
        return $this->hasOne(FestivalStreamEntitlement::class);
    }
}
