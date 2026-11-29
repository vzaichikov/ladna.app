<?php

namespace App\Actions;

use App\Enums\FestivalEditionStatus;
use App\Models\Account;
use App\Models\Event;
use App\Models\FestivalEdition;
use Illuminate\Support\Collection;

class BuildStudioPublicListings
{
    /**
     * @return array{events: Collection<int, Event>, festivals: Collection<int, FestivalEdition>, listings: Collection<int, Event|FestivalEdition>}
     */
    public function __invoke(Account $account): array
    {
        $at = now();
        $events = $account->events()
            ->published()
            ->select(['id', 'account_id', 'slug', 'title', 'summary', 'starts_at', 'ends_at', 'timezone'])
            ->with(['media' => fn ($query) => $query
                ->select(['id', 'event_id', 'image_path', 'alt_text', 'sort_order', 'is_cover'])
                ->where('is_cover', true)])
            ->orderByRaw('CASE WHEN ends_at <= ? THEN 1 ELSE 0 END', [$at])
            ->orderByRaw('CASE WHEN ends_at > ? THEN starts_at END ASC', [$at])
            ->orderByRaw('CASE WHEN ends_at <= ? THEN starts_at END DESC', [$at])
            ->orderBy('id')
            ->limit(8)
            ->get();
        $festivals = collect();

        if ($account->enable_festivals) {
            $completed = FestivalEditionStatus::Completed->value;
            $festivals = $account->festivalEditions()
                ->published()->publiclyVisible()
                ->where('show_on_studio_page', true)
                ->select(['id', 'account_id', 'festival_series_id', 'slug', 'title', 'summary', 'status', 'starts_at', 'ends_at', 'timezone'])
                ->with('coverMedia')
                ->orderByRaw('CASE WHEN status = ? OR ends_at <= ? THEN 1 ELSE 0 END', [$completed, $at])
                ->orderByRaw('CASE WHEN status != ? AND ends_at > ? THEN starts_at END ASC', [$completed, $at])
                ->orderByRaw('CASE WHEN status = ? OR ends_at <= ? THEN starts_at END DESC', [$completed, $at])
                ->orderBy('id')
                ->limit(8)
                ->get();
        }

        $listings = $events->toBase()->concat($festivals)
            ->sortBy(function (Event|FestivalEdition $listing) use ($at): array {
                $isFestival = $listing instanceof FestivalEdition;
                $ended = $listing->ends_at->lessThanOrEqualTo($at)
                    || ($isFestival && $listing->status === FestivalEditionStatus::Completed);

                return [$ended ? 1 : 0, $ended ? -$listing->starts_at->timestamp : $listing->starts_at->timestamp, $isFestival ? 1 : 0, $listing->id];
            })
            ->take(8)->values();

        return compact('events', 'festivals', 'listings');
    }
}
