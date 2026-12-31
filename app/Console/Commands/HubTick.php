<?php

namespace App\Console\Commands;

use App\Models\Hub\HubEvent;
use App\Models\Hub\HubMaterial;
use App\Services\Hub\HubNotifier;
use Illuminate\Console\Command;

/**
 * Partner hub messages that go out on a schedule (run every 5 minutes):
 *  - announcements of training that has gone live (published now, or a scheduled time has passed)
 *  - announcements of newly published events
 *  - event reminders, 1 day and 1 hour before the start
 */
class HubTick extends Command
{
    protected $signature = 'hub:tick';

    protected $description = 'Send partner hub announcements and event reminders that are due';

    public function handle(HubNotifier $notifier): int
    {
        // Training that is live and asked to notify, not yet announced
        HubMaterial::query()->live()->where('notify_email', true)->whereNull('notified_at')->get()
            ->each(function (HubMaterial $m) use ($notifier) {
                $m->forceFill(['notified_at' => now()])->save();   // first, so a slow send is never repeated
                $n = $notifier->announceMaterial($m);
                $this->info("Announced \"{$m->title}\" to {$n}");
            });

        // Events published and asked to notify, not yet announced (only while still upcoming)
        HubEvent::query()->where('status', 'published')->where('notify_email', true)->whereNull('notified_at')->where('starts_at', '>', now())->get()
            ->each(function (HubEvent $e) use ($notifier) {
                $e->forceFill(['notified_at' => now()])->save();
                $n = $notifier->announceEvent($e);
                $this->info("Announced event \"{$e->title}\" to {$n}");
            });

        // Reminders
        HubEvent::query()->where('status', 'published')->where('starts_at', '>', now())->where('starts_at', '<=', now()->addDay())->get()
            ->each(function (HubEvent $e) use ($notifier) {
                $minutes = now()->diffInMinutes($e->starts_at, false);
                if ($e->remind_hour && $minutes <= 65) {
                    $due = $e->registrations()->where('reminders', true)->whereNull('hour_reminded_at')->get();
                    if ($due->isNotEmpty()) {
                        $e->registrations()->whereIn('id', $due->pluck('id'))->update(['hour_reminded_at' => now(), 'day_reminded_at' => now()]);
                        $this->info("1-hour reminder for \"{$e->title}\": " . $notifier->remind($e, 'hour', $due));
                    }
                } elseif ($e->remind_day && $minutes > 65) {
                    $due = $e->registrations()->where('reminders', true)->whereNull('day_reminded_at')->get();
                    if ($due->isNotEmpty()) {
                        $e->registrations()->whereIn('id', $due->pluck('id'))->update(['day_reminded_at' => now()]);
                        $this->info("1-day reminder for \"{$e->title}\": " . $notifier->remind($e, 'day', $due));
                    }
                }
            });

        return self::SUCCESS;
    }
}
