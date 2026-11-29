<?php

namespace App\Models;

use App\Enums\FestivalEditionStatus;
use App\Enums\FestivalRegistrationStatus;
use App\Enums\FestivalScheduleSlotType;
use Carbon\CarbonInterface;
use Database\Factories\FestivalEditionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['account_id', 'festival_series_id', 'slug', 'title', 'status', 'registration_status', 'summary', 'show_on_studio_page', 'is_private', 'description_html', 'rules_html', 'landing_template', 'landing_palette', 'venue_name', 'venue_address', 'venue_map_url', 'venue_directions', 'timezone', 'currency', 'starts_at', 'ends_at', 'age_reference_date', 'registration_opens_at', 'registration_closes_at', 'max_entries_per_participant', 'published_at', 'completed_at', 'cancelled_at', 'archived_at', 'assigned_seating_enabled', 'seating_floors', 'manual_battle_control', 'active_battle_match_id'])]
class FestivalEdition extends Model
{
    /** @use HasFactory<FestivalEditionFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'draft', 'registration_status' => 'closed', 'currency' => 'UAH', 'show_on_studio_page' => false, 'is_private' => false, 'landing_template' => 'general', 'landing_palette' => 'general', 'assigned_seating_enabled' => false, 'manual_battle_control' => false];

    protected function casts(): array
    {
        return [
            'assigned_seating_enabled' => 'boolean',
            'seating_floors' => 'array',
            'manual_battle_control' => 'boolean',
            'active_battle_match_id' => 'integer',
            'status' => FestivalEditionStatus::class,
            'registration_status' => FestivalRegistrationStatus::class,
            'show_on_studio_page' => 'boolean',
            'is_private' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'age_reference_date' => 'date',
            'registration_opens_at' => 'datetime',
            'registration_closes_at' => 'datetime',
            'max_entries_per_participant' => 'integer',
            'published_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereIn('status', [FestivalEditionStatus::Published->value, FestivalEditionStatus::InProgress->value, FestivalEditionStatus::Completed->value]);
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('is_private', false);
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('ends_at', '>=', now());
    }

    public function isCompleted(): bool
    {
        return $this->status === FestivalEditionStatus::Completed
            || ($this->ends_at?->lessThanOrEqualTo(now()) ?? false);
    }

    public function ticketSalesAreOpen(): bool
    {
        return in_array($this->status, [FestivalEditionStatus::Published, FestivalEditionStatus::InProgress], true)
            && $this->cancelled_at === null
            && ($this->ends_at?->isFuture() ?? false);
    }

    public function scopeTicketSalesOpen(Builder $query): Builder
    {
        return $query->whereIn('status', [FestivalEditionStatus::Published->value, FestivalEditionStatus::InProgress->value])
            ->whereNull('cancelled_at')
            ->where('ends_at', '>', now());
    }

    public function registrationIsOpen(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->registration_status === FestivalRegistrationStatus::Open
            && (! $this->registration_opens_at || $this->registration_opens_at->lessThan($at))
            && (! $this->registration_closes_at || $this->registration_closes_at->greaterThan($at))
            && in_array($this->status, [FestivalEditionStatus::Published, FestivalEditionStatus::InProgress], true);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(FestivalSeries::class, 'festival_series_id');
    }

    public function festivalPortalUsers(): HasMany
    {
        return $this->hasMany(FestivalPortalUser::class, 'account_id', 'account_id');
    }

    public function festivalSeries(): BelongsTo
    {
        return $this->series();
    }

    public function sections(): HasMany
    {
        return $this->hasMany(FestivalContentSection::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalContentSections(): HasMany
    {
        return $this->sections();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FestivalDocument::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalDocuments(): HasMany
    {
        return $this->documents();
    }

    public function media(): HasMany
    {
        return $this->hasMany(FestivalMedia::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalMedia(): HasMany
    {
        return $this->media();
    }

    public function coverMedia(): HasOne
    {
        return $this->hasOne(FestivalMedia::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query): Builder => $query->where('is_cover', true)->where('is_active', true),
        );
    }

    public function mobileCoverMedia(): HasOne
    {
        return $this->hasOne(FestivalMedia::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query): Builder => $query->where('is_mobile_cover', true)->where('is_active', true),
        );
    }

    public function stages(): HasMany
    {
        return $this->hasMany(FestivalStage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalStages(): HasMany
    {
        return $this->stages();
    }

    public function directions(): HasMany
    {
        return $this->hasMany(FestivalDirection::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalDirections(): HasMany
    {
        return $this->directions();
    }

    public function categories(): HasMany
    {
        return $this->hasMany(FestivalCategory::class)->orderBy('sort_order')->orderBy('id');
    }

    public function workflows(): HasMany
    {
        return $this->hasMany(FestivalWorkflow::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalWorkflows(): HasMany
    {
        return $this->workflows();
    }

    public function festivalRequirementDefinitions(): HasMany
    {
        return $this->hasMany(FestivalRequirementDefinition::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalChargeDefinitions(): HasMany
    {
        return $this->hasMany(FestivalChargeDefinition::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalRubrics(): HasMany
    {
        return $this->hasMany(FestivalRubric::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalCategories(): HasMany
    {
        return $this->categories();
    }

    public function entries(): HasMany
    {
        return $this->hasMany(FestivalEntry::class);
    }

    public function festivalEntries(): HasMany
    {
        return $this->entries();
    }

    public function results(): HasMany
    {
        return $this->hasMany(FestivalResult::class);
    }

    public function nominations(): HasMany
    {
        return $this->hasMany(FestivalNomination::class)->orderBy('sort_order')->orderBy('id');
    }

    public function festivalNominations(): HasMany
    {
        return $this->nominations();
    }

    public function sponsors(): HasMany
    {
        return $this->hasMany(FestivalSponsor::class)->orderBy('id');
    }

    public function festivalSponsors(): HasMany
    {
        return $this->sponsors();
    }

    public function scheduleSlots(): HasMany
    {
        return $this->hasMany(FestivalScheduleSlot::class);
    }

    public function publicProgramSlots(): HasMany
    {
        return $this->scheduleSlots()
            ->whereNotNull('published_at')
            ->whereHas('stage', fn (Builder $stage) => $stage->where('is_active', true))
            ->where(fn (Builder $slot) => $slot
                ->whereIn('type', [FestivalScheduleSlotType::CategoryHeader->value, FestivalScheduleSlotType::FreeHeader->value])
                ->orWhere(fn (Builder $timed) => $timed->whereNotNull('starts_at')->whereNotNull('ends_at')));
    }

    public function festivalScheduleSlots(): HasMany
    {
        return $this->scheduleSlots();
    }

    public function timelines(): HasMany
    {
        return $this->hasMany(FestivalTimeline::class)->orderBy('festival_stage_id')->orderBy('id');
    }

    public function festivalEntryRequirements(): HasManyThrough
    {
        return $this->hasManyThrough(FestivalEntryRequirement::class, FestivalEntry::class, 'festival_edition_id', 'festival_entry_id');
    }

    public function festivalCharges(): HasManyThrough
    {
        return $this->hasManyThrough(FestivalCharge::class, FestivalEntry::class, 'festival_edition_id', 'festival_entry_id');
    }

    public function festivalScoreSheets(): HasManyThrough
    {
        return $this->hasManyThrough(FestivalScoreSheet::class, FestivalEntry::class, 'festival_edition_id', 'festival_entry_id');
    }

    public function judgeAssignments(): HasMany
    {
        return $this->hasMany(FestivalJudgeAssignment::class);
    }

    public function festivalJudgeAssignments(): HasMany
    {
        return $this->judgeAssignments();
    }

    public function festivalTickets(): HasMany
    {
        return $this->hasMany(FestivalTicket::class);
    }

    public function seats(): HasMany
    {
        return $this->hasMany(FestivalSeat::class);
    }

    public function admissionTypes(): HasMany
    {
        return $this->hasMany(FestivalAdmissionType::class)->orderBy('sort_order')->orderBy('id');
    }

    public function promoCodes(): HasMany
    {
        return $this->hasMany(FestivalPromoCode::class)->latest('id');
    }

    public function festivalPromoCodes(): HasMany
    {
        return $this->promoCodes();
    }

    public function onlineStream(): HasOne
    {
        return $this->hasOne(FestivalOnlineStream::class);
    }

    public function festivalAdmissionTypes(): HasMany
    {
        return $this->admissionTypes();
    }

    public function ticketOrders(): HasMany
    {
        return $this->hasMany(FestivalTicketOrder::class);
    }

    public function cashEntries(): HasMany
    {
        return $this->hasMany(FestivalCashEntry::class);
    }

    public function festivalTicketOrders(): HasMany
    {
        return $this->ticketOrders();
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(FestivalTicket::class);
    }

    public function entrancePasses(): HasMany
    {
        return $this->hasMany(FestivalEntrancePass::class);
    }

    public function festivalEntrancePasses(): HasMany
    {
        return $this->entrancePasses();
    }

    public function purchase(): HasOne
    {
        return $this->hasOne(FestivalEditionPurchase::class);
    }
}
