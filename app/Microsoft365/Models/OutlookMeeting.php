<?php

declare(strict_types=1);

namespace App\Microsoft365\Models;

use App\Models\Concerns\HasUuids;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Cached Outlook meeting of one user (one occurrence of a meeting), read from Microsoft Graph.
 *
 * Deliberately not audited and never serialized directly: the subject is personal data.
 * Only meetings that passed OutlookMeetingEligibility are ever stored.
 *
 * The organizer address and the attendee list (Phase 5, D-09) are personal data of the owner of the row only:
 * they feed the owner's project suggestions, are scrubbed with the rest of an ineligible meeting and are never
 * serialized (OutlookMeetingResource is an allow-list without them).
 *
 * @property string $id
 * @property string $user_id
 * @property string $graph_id
 * @property string|null $series_master_id
 * @property Carbon|null $original_start
 * @property string $event_type
 * @property string|null $subject
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $organizer_name
 * @property string|null $organizer_address
 * @property array<int, mixed>|null $attendees
 * @property int|null $attendee_count
 * @property bool $is_organizer
 * @property bool $is_online_meeting
 * @property string|null $show_as
 * @property string|null $web_link
 * @property Carbon $last_seen_at
 * @property Carbon|null $gone_at
 * @property Carbon|null $dismissed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 *
 * @method static Builder<OutlookMeeting> notOfIgnoredSeries()
 * @method static Builder<OutlookMeeting> notConverted()
 */
class OutlookMeeting extends Model
{
    use HasUuids;

    /**
     * @var string
     */
    protected $table = 'outlook_meetings';

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'original_start' => 'datetime',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'is_organizer' => 'boolean',
        'is_online_meeting' => 'boolean',
        'attendees' => 'array',
        'attendee_count' => 'integer',
        'last_seen_at' => 'datetime',
        'gone_at' => 'datetime',
        'dismissed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Leaves out the occurrences of a series the user chose to ignore (Phase 5 D-10).
     *
     * @param  Builder<OutlookMeeting>  $builder
     * @return Builder<OutlookMeeting>
     */
    public function scopeNotOfIgnoredSeries(Builder $builder): Builder
    {
        return $builder->whereNotExists(function (QueryBuilder $settings): void {
            $settings->selectRaw('1')
                ->from('outlook_series_settings')
                ->whereColumn('outlook_series_settings.user_id', 'outlook_meetings.user_id')
                ->whereColumn('outlook_series_settings.series_master_id', 'outlook_meetings.series_master_id')
                ->whereNotNull('outlook_series_settings.ignored_at');
        });
    }

    /**
     * Leaves out the meetings converted into a time entry while that entry exists and still belongs to the
     * user (Phase 4 D-04). An entry deleted anywhere drops its link (cascade); an entry moved to another
     * user no longer hides the meeting. Only an active link hides it (Phase 6 D-03): a released link (a
     * started meeting Outlook moved) lets the meeting show at its new slot.
     *
     * @param  Builder<OutlookMeeting>  $builder
     * @return Builder<OutlookMeeting>
     */
    public function scopeNotConverted(Builder $builder): Builder
    {
        return $builder->whereNotExists(function (QueryBuilder $query): void {
            $query->selectRaw('1')
                ->from('outlook_meeting_links')
                ->join('time_entries', 'time_entries.id', '=', 'outlook_meeting_links.time_entry_id')
                ->whereColumn('outlook_meeting_links.user_id', 'outlook_meetings.user_id')
                ->whereColumn('outlook_meeting_links.graph_id', 'outlook_meetings.graph_id')
                ->whereColumn('time_entries.user_id', 'outlook_meeting_links.user_id')
                ->whereNull('outlook_meeting_links.released_at');
        });
    }
}
