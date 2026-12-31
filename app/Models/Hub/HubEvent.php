<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** An online training session, physical meeting, webinar or workshop on /partners/events. */
class HubEvent extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_events';

    protected $fillable = ['title', 'slug', 'type', 'starts_at', 'ends_at', 'location', 'join_url', 'capacity', 'summary', 'description',
        'status', 'recording_material_id', 'remind_day', 'remind_hour', 'notify_email', 'notified_at', 'created_by', 'updated_by'];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'notified_at' => 'datetime',
        'remind_day' => 'boolean', 'remind_hour' => 'boolean', 'notify_email' => 'boolean', 'capacity' => 'integer',
    ];

    public function registrations()
    {
        return $this->hasMany(HubRegistration::class, 'event_id');
    }

    public function recording()
    {
        return $this->belongsTo(HubMaterial::class, 'recording_material_id');
    }

    public function scopeVisible(Builder $q): Builder
    {
        return $q->whereIn('status', ['published', 'cancelled']);
    }

    public function scopeUpcoming(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->where('ends_at', '>=', now())->orWhere(fn ($x) => $x->whereNull('ends_at')->where('starts_at', '>=', now()->subHours(2))));
    }

    public function scopePast(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->where('ends_at', '<', now())->orWhere(fn ($x) => $x->whereNull('ends_at')->where('starts_at', '<', now()->subHours(2))));
    }

    public function typeLabel(): string
    {
        return config('hub.event_types.' . $this->type, Str::headline($this->type));
    }

    /** Start and end in Lusaka time. */
    public function localStart(): Carbon
    {
        return $this->starts_at->copy()->timezone(config('hub.timezone'));
    }

    public function localEnd(): ?Carbon
    {
        return $this->ends_at?->copy()->timezone(config('hub.timezone'));
    }

    /** "Thu 14 Jan 2027" */
    public function dateLabel(): string
    {
        return $this->localStart()->format('D j M Y');
    }

    /** "19:00–20:00" */
    public function timeLabel(): string
    {
        return $this->localStart()->format('H:i') . ($this->ends_at ? '–' . $this->localEnd()->format('H:i') : '');
    }

    public function isPast(): bool
    {
        return ($this->ends_at ?? $this->starts_at->copy()->addHours(2))->isPast();
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function registeredCount(): int
    {
        return $this->registrations_count ?? $this->registrations()->count();
    }

    public function placesLeft(): ?int
    {
        return $this->capacity ? max(0, $this->capacity - $this->registeredCount()) : null;
    }

    public function isFull(): bool
    {
        return $this->capacity !== null && $this->placesLeft() === 0;
    }

    public function canRegister(): bool
    {
        return $this->status === 'published' && ! $this->isPast() && ! $this->isFull();
    }

    public function descriptionHtml(): string
    {
        return $this->description ? Str::markdown($this->description, ['html_input' => 'strip', 'allow_unsafe_links' => false]) : '';
    }

    /** An iCalendar file for "Add to calendar". */
    public function toIcs(): string
    {
        $fmt = fn (Carbon $d) => $d->copy()->utc()->format('Ymd\THis\Z');
        $esc = fn (?string $s) => str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], (string) $s);
        $end = $this->ends_at ?? $this->starts_at->copy()->addHour();
        $desc = trim(($this->summary ? $this->summary . "\n\n" : '') . ($this->join_url ? 'Join: ' . $this->join_url . "\n" : '') . route('hub.event', $this));

        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//ZamPayroll//Partner events//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:hub-event-' . $this->id . '@' . (parse_url(config('app.url'), PHP_URL_HOST) ?: 'zampayroll'),
            'DTSTAMP:' . $fmt(now()),
            'DTSTART:' . $fmt($this->starts_at),
            'DTEND:' . $fmt($end),
            'SUMMARY:' . $esc($this->title),
            'DESCRIPTION:' . $esc($desc),
            'LOCATION:' . $esc($this->join_url ?: $this->location),
            'URL:' . route('hub.event', $this),
            'STATUS:' . ($this->isCancelled() ? 'CANCELLED' : 'CONFIRMED'),
            'END:VEVENT', 'END:VCALENDAR',
        ];

        return implode("\r\n", $lines) . "\r\n";
    }

    public function googleCalendarUrl(): string
    {
        $fmt = fn (Carbon $d) => $d->copy()->utc()->format('Ymd\THis\Z');
        $end = $this->ends_at ?? $this->starts_at->copy()->addHour();

        return 'https://calendar.google.com/calendar/render?' . http_build_query([
            'action' => 'TEMPLATE', 'text' => $this->title,
            'dates' => $fmt($this->starts_at) . '/' . $fmt($end),
            'details' => trim(($this->join_url ? 'Join: ' . $this->join_url . "\n" : '') . route('hub.event', $this)),
            'location' => $this->join_url ?: (string) $this->location,
        ]);
    }

    public static function uniqueSlug(string $title, Carbon $start, ?int $ignoreId = null): string
    {
        $base = Str::slug(Str::limit($title, 160, '') . ' ' . $start->copy()->timezone(config('hub.timezone'))->format('Y-m-d')) ?: 'event';
        $slug = $base;
        $i = 2;
        while (static::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
