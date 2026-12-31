<?php

namespace App\Services\Hub;

use App\Models\Hub\HubEvent;
use App\Models\Hub\HubMaterial;
use App\Models\Hub\HubRegistration;
use App\Models\Hub\HubSubscriber;
use App\Models\Partner;
use App\Services\Hub\Channels\Channel;
use App\Services\Hub\Channels\EmailChannel;
use App\Services\Hub\Channels\WhatsAppChannel;
use Illuminate\Support\Collection;

/**
 * Everything the partner hub sends: announcements of new training and events,
 * registration confirmations, event reminders, cancellations and messages to
 * an event's registrations. Each message goes through every channel that is on.
 */
class HubNotifier
{
    /** @return Channel[] */
    public function channels(): array
    {
        return array_values(array_filter([new EmailChannel(), new WhatsAppChannel()], fn (Channel $c) => $c->available()));
    }

    /** Active partners are added to the subscriber list (once); anyone who unsubscribed stays off it. */
    public function syncPartners(): void
    {
        Partner::query()->where('status', 'active')->get(['name', 'email', 'phone'])
            ->each(fn ($p) => HubSubscriber::add($p->email, $p->name, 'partner', false, $p->phone));
    }

    /** Everyone an announcement goes to. */
    public function audience(): Collection
    {
        $this->syncPartners();

        return HubSubscriber::query()->active()->orderBy('id')->get()
            ->map(fn (HubSubscriber $s) => new Recipient($s->email, $s->name, $s->phone, route('hub.unsubscribe', $s->token)));
    }

    public function audienceCount(): int
    {
        $partners = Partner::query()->where('status', 'active')->pluck('email')->map(fn ($e) => mb_strtolower($e));
        $subs = HubSubscriber::query()->active()->pluck('email');
        $off = HubSubscriber::query()->whereNotNull('unsubscribed_at')->pluck('email');

        return $partners->merge($subs)->unique()->diff($off)->count();
    }

    /** Sends one message to many people. Returns how many got it on at least one channel. */
    public function broadcast(HubMessage $message, iterable $recipients): int
    {
        $sent = 0;
        $channels = $this->channels();
        foreach ($recipients as $to) {
            $ok = false;
            foreach ($channels as $channel) {
                $ok = $channel->send($message, $to) || $ok;
            }
            $sent += $ok ? 1 : 0;
        }

        return $sent;
    }

    public function announceMaterial(HubMaterial $m): int
    {
        $msg = new HubMessage(
            kind: 'material',
            subject: 'New on ZamPayroll partner training: ' . $m->title,
            heading: $m->title,
            lines: array_filter([$m->summary, 'It\'s free to watch and download on the partner training page.']),
            buttonUrl: route('hub.material', $m),
            buttonLabel: $m->isVideo() ? 'Watch now' : 'Open it',
            details: array_filter(['Type' => $m->badge(), 'Category' => $m->category?->name]),
        );

        return $this->broadcast($msg, $this->audience());
    }

    public function announceEvent(HubEvent $e): int
    {
        $msg = new HubMessage(
            kind: 'event',
            subject: 'New ' . strtolower($e->typeLabel()) . ': ' . $e->title . ' · ' . $e->dateLabel(),
            heading: $e->title,
            lines: array_filter([$e->summary, 'Registration is free.']),
            buttonUrl: route('hub.event', $e),
            buttonLabel: 'See details and register',
            details: $this->eventDetails($e),
        );

        return $this->broadcast($msg, $this->audience());
    }

    public function registered(HubRegistration $r): bool
    {
        $e = $r->event;
        $msg = new HubMessage(
            kind: 'registered',
            subject: 'You\'re registered: ' . $e->title . ' · ' . $e->dateLabel(),
            heading: 'You\'re registered, ' . (explode(' ', trim($r->name))[0] ?: 'there'),
            lines: ['Thanks for registering for ' . $e->title . '. The details are below, and a calendar file is attached.',
                $r->reminders ? 'We\'ll remind you before it starts.' : ''],
            buttonUrl: $e->join_url ?: route('hub.event', $e),
            buttonLabel: $e->join_url ? 'Join link' : 'Event page',
            details: $this->eventDetails($e),
            attachments: [['name' => 'event.ics', 'data' => $e->toIcs(), 'mime' => 'text/calendar']],
        );

        return $this->broadcast($msg, [new Recipient($r->email, $r->name, $r->phone)]) > 0;
    }

    /** $when: "day" or "hour". */
    public function remind(HubEvent $e, string $when, iterable $registrations): int
    {
        $msg = new HubMessage(
            kind: 'reminder',
            subject: ($when === 'hour' ? 'Starting in 1 hour: ' : 'Tomorrow: ') . $e->title,
            heading: $when === 'hour' ? $e->title . ' starts in 1 hour' : $e->title . ' is tomorrow',
            lines: array_filter([$e->join_url ? 'Use the join link below when it\'s time.' : ($e->location ? 'See you at ' . $e->location . '.' : null)]),
            buttonUrl: $e->join_url ?: route('hub.event', $e),
            buttonLabel: $e->join_url ? 'Join' : 'Event page',
            details: $this->eventDetails($e),
        );

        return $this->broadcast($msg, collect($registrations)->map(fn (HubRegistration $r) => new Recipient($r->email, $r->name, $r->phone)));
    }

    public function cancelled(HubEvent $e, ?string $note = null): int
    {
        $msg = new HubMessage(
            kind: 'cancelled',
            subject: 'Cancelled: ' . $e->title . ' · ' . $e->dateLabel(),
            heading: $e->title . ' has been cancelled',
            lines: array_filter([$note, 'We\'re sorry for the change. See the events page for other sessions.']),
            buttonUrl: route('hub.events'),
            buttonLabel: 'See other events',
        );

        return $this->broadcast($msg, $e->registrations()->get()->map(fn ($r) => new Recipient($r->email, $r->name, $r->phone)));
    }

    public function messageRegistrations(HubEvent $e, string $subject, string $body): int
    {
        $msg = new HubMessage(
            kind: 'message',
            subject: $subject,
            heading: $e->title,
            lines: preg_split('/\R{2,}/', trim($body)),
            buttonUrl: $e->join_url ?: route('hub.event', $e),
            buttonLabel: $e->join_url ? 'Join link' : 'Event page',
            details: $this->eventDetails($e),
        );

        return $this->broadcast($msg, $e->registrations()->get()->map(fn ($r) => new Recipient($r->email, $r->name, $r->phone)));
    }

    private function eventDetails(HubEvent $e): array
    {
        return array_filter([
            'Date'  => $e->dateLabel(),
            'Time'  => $e->timeLabel() . ' (Lusaka time)',
            'Where' => $e->location,
            'Join'  => $e->join_url,
        ]);
    }
}
