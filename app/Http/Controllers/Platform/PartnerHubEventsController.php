<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Hub\HubEvent;
use App\Models\Hub\HubMaterial;
use App\Models\Hub\HubRegistration;
use App\Services\Hub\HubNotifier;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Admin console → Partner hub → Events: sessions, meetings and who registered. */
class PartnerHubEventsController extends Controller
{
    public function __construct(private PartnerHubAdminController $hub)
    {
    }

    public function index()
    {
        $all = HubEvent::query()->withCount('registrations')->orderBy('starts_at')->get();

        return view('platform.hub.events', array_merge($this->hub->tabCounts(), [
            'drafts'   => $all->where('status', 'draft')->values(),
            'upcoming' => $all->where('status', '!=', 'draft')->reject->isPast()->values(),
            'past'     => $all->where('status', '!=', 'draft')->filter->isPast()->sortByDesc('starts_at')->values(),
        ]));
    }

    public function create(HubNotifier $notifier)
    {
        $e = new HubEvent(['type' => 'online_training', 'remind_day' => true, 'remind_hour' => true, 'notify_email' => true, 'status' => 'draft']);

        return view('platform.hub.event-form', $this->formData($e, $notifier));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $e = new HubEvent();
        $this->fill($e, $data, $request);
        $e->slug = HubEvent::uniqueSlug($e->title, $e->starts_at);
        $e->created_by = $request->user()->id;
        $e->save();
        Audit::record('hub.event.created', $e, "Partner hub: added event \"{$e->title}\" on {$e->dateLabel()} ({$e->status})", [], null);

        return redirect()->route('platform.hub.events.edit', $e)->with('success', $this->savedMessage($e));
    }

    public function edit(HubEvent $event, HubNotifier $notifier)
    {
        return view('platform.hub.event-form', $this->formData($event, $notifier));
    }

    public function update(Request $request, HubEvent $event)
    {
        abort_if($event->isCancelled(), 403, 'This event is cancelled.');
        $data = $this->validated($request);
        $oldStart = $event->starts_at?->copy();
        $this->fill($event, $data, $request);
        if ($oldStart && ! $oldStart->eq($event->starts_at)) {
            // New time: reminders are due again
            $event->registrations()->update(['day_reminded_at' => null, 'hour_reminded_at' => null]);
        }
        $event->save();
        Audit::record('hub.event.updated', $event, "Partner hub: updated event \"{$event->title}\" ({$event->status})", [], null);

        return redirect()->route('platform.hub.events.edit', $event)->with('success', $this->savedMessage($event));
    }

    public function cancel(Request $request, HubEvent $event, HubNotifier $notifier)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $event->forceFill(['status' => 'cancelled', 'updated_by' => $request->user()->id])->save();
        $sent = $request->boolean('tell_registrations') ? $notifier->cancelled($event, $data['note'] ?? null) : 0;
        Audit::record('hub.event.cancelled', $event, "Partner hub: cancelled \"{$event->title}\"" . ($sent ? ", told {$sent} people" : ''), [], null);

        return back()->with('success', 'Event cancelled.' . ($sent ? " We emailed {$sent} registered " . ($sent === 1 ? 'person' : 'people') . '.' : ''));
    }

    public function destroy(HubEvent $event)
    {
        abort_if($event->registrations()->exists(), 403, 'People have registered. Cancel the event instead of deleting it.');
        $title = $event->title;
        $event->delete();
        Audit::record('hub.event.deleted', null, "Partner hub: deleted event \"{$title}\"", [], null);

        return redirect()->route('platform.hub.events')->with('success', "Deleted \"{$title}\".");
    }

    public function attendance(Request $request, HubEvent $event)
    {
        $ids = collect($request->input('attended', []))->map(fn ($v) => (int) $v)->all();
        $event->registrations()->update(['attended' => false]);
        if ($ids) {
            $event->registrations()->whereIn('id', $ids)->update(['attended' => true]);
        }
        Audit::record('hub.event.attendance', $event, 'Partner hub: marked ' . count($ids) . " attended for \"{$event->title}\"", [], null);

        return back()->with('success', 'Attendance saved: ' . count($ids) . ' attended.');
    }

    public function message(Request $request, HubEvent $event, HubNotifier $notifier)
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'body'    => ['required', 'string', 'max:5000'],
        ], ['body.required' => 'Write the message.']);
        $sent = $notifier->messageRegistrations($event, $data['subject'], $data['body']);
        Audit::record('hub.event.message', $event, "Partner hub: emailed {$sent} registered for \"{$event->title}\": {$data['subject']}", [], null);

        return back()->with('success', "Sent to {$sent} " . ($sent === 1 ? 'person' : 'people') . '.');
    }

    public function removeRegistration(HubEvent $event, HubRegistration $registration)
    {
        abort_unless($registration->event_id === $event->id, 404);
        $registration->delete();

        return back()->with('success', "Removed {$registration->name}.");
    }

    public function csv(HubEvent $event)
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Name', 'Email', 'WhatsApp', 'Partner code', 'Partner', 'Registered', 'Reminders', 'Attended']);
        foreach ($event->registrations()->with('partner')->orderBy('id')->get() as $r) {
            fputcsv($out, [$r->name, $r->email, $r->phone, $r->partner_code, $r->partner?->name,
                $r->created_at?->copy()->timezone(config('hub.timezone'))->format('Y-m-d H:i'), $r->reminders ? 'yes' : 'no', $r->attended ? 'yes' : 'no']);
        }
        rewind($out);

        return response(stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="registrations-' . $event->slug . '.csv"',
        ]);
    }

    private function formData(HubEvent $e, HubNotifier $notifier): array
    {
        $regs = $e->exists ? $e->registrations()->with('partner')->orderBy('id')->get() : collect();

        return array_merge($this->hub->tabCounts(), [
            'e'          => $e,
            'types'      => config('hub.event_types'),
            'recordings' => HubMaterial::query()->whereIn('kind', ['video_file', 'video_link'])->orderByDesc('id')->get(['id', 'title']),
            'regs'       => $regs,
            'audience'   => $notifier->audienceCount(),
            'tz'         => config('hub.timezone'),
        ]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title'                 => ['required', 'string', 'max:200'],
            'type'                  => ['required', Rule::in(array_keys(config('hub.event_types')))],
            'date'                  => ['required', 'date_format:Y-m-d'],
            'start_time'            => ['required', 'date_format:H:i'],
            'end_time'              => ['nullable', 'date_format:H:i', 'after:start_time'],
            'location'              => ['nullable', 'string', 'max:255'],
            'join_url'              => ['nullable', 'url', 'max:500'],
            'capacity'              => ['nullable', 'integer', 'min:1', 'max:100000'],
            'summary'               => ['nullable', 'string', 'max:300'],
            'description'           => ['nullable', 'string', 'max:20000'],
            'status'                => ['required', Rule::in(['draft', 'published'])],
            'recording_material_id' => ['nullable', 'integer', Rule::exists(HubMaterial::class, 'id')],
        ], ['end_time.after' => 'The end time must be after the start.']);
    }

    private function fill(HubEvent $e, array $data, Request $request): void
    {
        $tz = config('hub.timezone');
        $start = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['start_time'], $tz)->utc();
        $end = ! empty($data['end_time']) ? Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['end_time'], $tz)->utc() : null;

        $e->fill([
            'title'                 => $data['title'],
            'type'                  => $data['type'],
            'starts_at'             => $start,
            'ends_at'               => $end,
            'location'              => $data['location'] ?? null,
            'join_url'              => $data['join_url'] ?? null,
            'capacity'              => $data['capacity'] ?? null,
            'summary'               => $data['summary'] ?? null,
            'description'           => $data['description'] ?? null,
            'status'                => $data['status'],
            'recording_material_id' => $data['recording_material_id'] ?? null,
            'remind_day'            => $request->boolean('remind_day'),
            'remind_hour'           => $request->boolean('remind_hour'),
            'notify_email'          => $request->boolean('notify_email'),
            'updated_by'            => $request->user()->id,
        ]);
    }

    private function savedMessage(HubEvent $e): string
    {
        if ($e->status === 'draft') {
            return 'Saved as a draft. Only admins can see it.';
        }

        return 'Saved. It\'s on the events page.' . ($e->notify_email && ! $e->notified_at && ! $e->isPast()
            ? ' The announcement email goes out within 5 minutes.' : '');
    }
}
