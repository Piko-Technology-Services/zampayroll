@extends('platform.layout')
@section('title', ($e->exists ? $e->title : 'New event') . ' · Partner hub')
@section('content')
@php
    $v = fn ($key, $default = null) => old($key, $default);
    $start = $e->starts_at?->copy()->timezone($tz);
    $end = $e->ends_at?->copy()->timezone($tz);
    $checked = fn ($key, $current) => old('_token') ? (bool) old($key) : (bool) $current;
    $locked = $e->isCancelled();
    $attended = $regs->where('attended', true)->count();
    $partners = $regs->whereNotNull('partner_id')->count();
@endphp
<div class="pr-head">
    <div>
        <h1>{{ $e->exists ? $e->title : 'New event' }}
            @if($e->exists)<span class="hub-tag {{ $e->status }}" style="vertical-align:middle;font-family:var(--zp-font)">{{ ucfirst($e->status) }}</span>@endif</h1>
        <p>@if($e->exists)<a href="{{ route('hub.event', $e) }}" target="_blank">{{ route('hub.event', $e) }}</a>@else Online training, meetings, webinars and workshops for /partners/events. Times are Lusaka time.@endif</p>
    </div>
    <div class="pr-head-actions">
        @if($e->exists)<a class="pp-btn pp-btn-ghost" href="{{ route('hub.event', $e) }}" target="_blank"><i class="bi bi-eye"></i> {{ $e->status === 'draft' ? 'Preview' : 'View public page' }}</a>@endif
        <a class="pp-btn" href="{{ route('platform.hub.events') }}"><i class="bi bi-arrow-left"></i> Back</a>
    </div>
</div>
@include('platform.hub._tabs')

@if($locked)<div class="pl-alert bad"><i class="bi bi-x-circle"></i> This event is cancelled. It still shows on the events page, marked cancelled.</div>@endif

<form method="POST" action="{{ $e->exists ? route('platform.hub.events.update', $e) : route('platform.hub.events.store') }}">
    @csrf
    @if($e->exists) @method('PUT') @endif
    <fieldset @disabled($locked) style="border:0;margin:0;padding:0">
    <div class="hub-two">
        <div class="l">
            <section class="pr-card">
                <div class="pp-grid">
                    <div class="pp-field" style="grid-column:span 2"><label for="title">Title</label><input class="pp-input" id="title" name="title" value="{{ $v('title', $e->title) }}" maxlength="200" required></div>
                    <div class="pp-field"><label for="type">Type</label>
                        <select class="pp-input" id="type" name="type">@foreach($types as $k => $label)<option value="{{ $k }}" @selected($v('type', $e->type) === $k)>{{ $label }}</option>@endforeach</select></div>
                    <div class="pp-field"><label for="capacity">Places <small class="pp-muted">(empty: no limit)</small></label><input class="pp-input" type="number" min="1" id="capacity" name="capacity" value="{{ $v('capacity', $e->capacity) }}"></div>
                    <div class="pp-field"><label for="date">Date</label><input class="pp-input" type="date" id="date" name="date" value="{{ $v('date', $start?->format('Y-m-d')) }}" required></div>
                    <div class="pp-field"><label for="start_time">Starts</label><input class="pp-input" type="time" id="start_time" name="start_time" value="{{ $v('start_time', $start?->format('H:i') ?? '19:00') }}" required></div>
                    <div class="pp-field"><label for="end_time">Ends</label><input class="pp-input" type="time" id="end_time" name="end_time" value="{{ $v('end_time', $end?->format('H:i') ?? '20:00') }}"></div>
                    <div class="pp-field"><label for="location">Where <small class="pp-muted">(venue, or e.g. Google Meet)</small></label><input class="pp-input" id="location" name="location" value="{{ $v('location', $e->location) }}" maxlength="255"></div>
                    <div class="pp-field" style="grid-column:span 2"><label for="join_url">Join link <small class="pp-muted">(shown on the event page and in emails)</small></label><input class="pp-input" type="url" id="join_url" name="join_url" value="{{ $v('join_url', $e->join_url) }}" maxlength="500" placeholder="https://meet.google.com/…"></div>
                    <div class="pp-field" style="grid-column:span 2"><label for="summary">One-line summary</label><input class="pp-input" id="summary" name="summary" value="{{ $v('summary', $e->summary) }}" maxlength="300"></div>
                    <div class="pp-field" style="grid-column:span 2"><label for="description">What we'll cover</label><textarea class="pp-input" id="description" name="description" rows="7">{{ $v('description', $e->description) }}</textarea>
                        <p class="hub-note">Plain text, or Markdown: - lists, **bold**, [links](https://…).</p></div>
                    <div class="pp-field" style="grid-column:span 2"><label for="recording_material_id">Recording <small class="pp-muted">(after the event; add the video in Materials first)</small></label>
                        <select class="pp-input" id="recording_material_id" name="recording_material_id"><option value="">None yet</option>
                            @foreach($recordings as $r)<option value="{{ $r->id }}" @selected((string) $v('recording_material_id', $e->recording_material_id) === (string) $r->id)>{{ $r->title }}</option>@endforeach
                        </select></div>
                </div>
            </section>
        </div>
        <div class="r">
            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem">Status</h2>
                <label class="hub-check"><input type="radio" name="status" value="draft" @checked($v('status', $e->status) === 'draft')>Draft <small class="pp-muted">(only admins see it)</small></label>
                <label class="hub-check"><input type="radio" name="status" value="published" @checked($v('status', $e->status) === 'published')>Published <small class="pp-muted">(open for registration)</small></label>
            </section>
            <section class="pr-card">
                <h2 style="font-size:1.05rem;margin:0 0 .6rem">Messages</h2>
                @if($e->notified_at)
                    <p class="hub-note" style="margin:0 0 .5rem">Announced by email on {{ $e->notified_at->copy()->timezone($tz)->format('j M Y, H:i') }}.</p>
                @else
                    <label class="hub-check"><input type="checkbox" name="notify_email" value="1" @checked($checked('notify_email', $e->notify_email))><span>Announce by email when published<br><small class="pp-muted">{{ number_format($audience) }} active partners and subscribers</small></span></label>
                @endif
                <label class="hub-check"><input type="checkbox" name="remind_day" value="1" @checked($checked('remind_day', $e->remind_day))>Remind registered people 1 day before</label>
                <label class="hub-check"><input type="checkbox" name="remind_hour" value="1" @checked($checked('remind_hour', $e->remind_hour))>Remind 1 hour before</label>
                <label class="hub-check" style="color:#6B7A70"><input type="checkbox" disabled>WhatsApp (coming soon)</label>
                <p class="hub-note">Everyone who registers gets a confirmation email with a calendar invite straight away.</p>
            </section>
            @unless($locked)<button class="pp-btn pp-btn-primary" type="submit" style="justify-content:center;min-height:48px">Save</button>@endunless
        </div>
    </div>
    </fieldset>
</form>

@if($e->exists)
    <section class="pr-card" style="margin-top:1.2rem">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.6rem">
            <h2 style="font-size:1.15rem;margin:0;flex:1 1 280px">Registrations · {{ $regs->count() }}{{ $e->capacity ? ' of ' . $e->capacity : '' }}</h2>
            @if($regs->isNotEmpty())<a class="pp-btn pp-btn-ghost pp-btn-sm" href="{{ route('platform.hub.events.csv', $e) }}"><i class="bi bi-download"></i> Download CSV</a>@endif
        </div>
        <div class="hub-stats">
            <div><span>Registered</span><b>{{ $regs->count() }}</b></div>
            <div><span>Partners</span><b>{{ $partners }}</b></div>
            <div><span>Not yet partners</span><b>{{ $regs->count() - $partners }}</b></div>
            <div><span>{{ $e->isPast() ? 'Attended' : 'Places left' }}</span><b>{{ $e->isPast() ? $attended : ($e->capacity ? max(0, $e->capacity - $regs->count()) : '—') }}</b></div>
        </div>
        @if($regs->isEmpty())
            <p class="pp-muted" style="margin:0">No one has registered yet.</p>
        @else
            <form method="POST" action="{{ route('platform.hub.events.attendance', $e) }}">
                @csrf
                <div class="pr-tablewrap">
                    <table class="pr-table">
                        <thead><tr><th>Name</th><th>Email</th><th>WhatsApp</th><th>Partner</th><th>Registered</th><th>Attended</th><th></th></tr></thead>
                        <tbody>
                        @foreach($regs as $r)
                            <tr>
                                <td><b>{{ $r->name }}</b></td>
                                <td>{{ $r->email }}</td>
                                <td>{{ $r->phone ?: '—' }}</td>
                                <td>{{ $r->partner ? $r->partner->code : ($r->partner_code ? $r->partner_code . ' (not found)' : 'Not a partner') }}</td>
                                <td>{{ $r->created_at->copy()->timezone($tz)->format('j M, H:i') }}</td>
                                <td><label style="display:flex;gap:.4rem;align-items:center"><input type="checkbox" name="attended[]" value="{{ $r->id }}" @checked($r->attended) style="width:18px;height:18px">{{ $r->attended ? 'Yes' : '' }}</label></td>
                                <td style="text-align:right"><button class="pp-btn pp-btn-ghost pp-btn-sm" type="submit" form="rm{{ $r->id }}" style="color:var(--zp-red)">Remove</button></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <button class="pp-btn pp-btn-ghost pp-btn-sm" style="margin-top:.6rem"><i class="bi bi-check2-square"></i> Save attendance</button>
                <p class="hub-note">Attendance is kept for each person, ready for certificates when the online course is added.</p>
            </form>
            @foreach($regs as $r)
                <form id="rm{{ $r->id }}" method="POST" action="{{ route('platform.hub.events.registrations.destroy', [$e, $r]) }}" onsubmit="return confirm('Remove {{ addslashes($r->name) }} from this event?')">@csrf @method('DELETE')</form>
            @endforeach

            <details style="margin-top:1rem">
                <summary style="cursor:pointer;font-weight:700">Email everyone registered</summary>
                <form method="POST" action="{{ route('platform.hub.events.message', $e) }}" style="margin-top:.6rem;max-width:640px">
                    @csrf
                    <div class="pp-field"><label for="m_subject">Subject</label><input class="pp-input" id="m_subject" name="subject" maxlength="150" required value="{{ old('subject', 'Update: ' . $e->title) }}"></div>
                    <div class="pp-field"><label for="m_body">Message</label><textarea class="pp-input" id="m_body" name="body" rows="5" required>{{ old('body') }}</textarea></div>
                    <p class="hub-note">The date, time and join link are added under your message.</p>
                    <button class="pp-btn pp-btn-primary pp-btn-sm" onclick="return confirm('Send this to {{ $regs->count() }} {{ $regs->count() === 1 ? 'person' : 'people' }}?')">Send to {{ $regs->count() }}</button>
                </form>
            </details>
        @endif
    </section>

    @unless($locked)
        <section class="pr-card" style="margin-top:1.2rem">
            <h2 style="font-size:1.05rem;margin:0 0 .5rem">Cancel or delete</h2>
            <form method="POST" action="{{ route('platform.hub.events.cancel', $e) }}" onsubmit="return confirm('Cancel {{ addslashes($e->title) }}?')" style="max-width:640px">
                @csrf
                <div class="pp-field"><label for="note">Note for registered people <small class="pp-muted">(optional)</small></label><input class="pp-input" id="note" name="note" maxlength="1000" placeholder="e.g. We'll move it to next week and let you know the new date."></div>
                <label class="hub-check"><input type="checkbox" name="tell_registrations" value="1" checked>Email the {{ $regs->count() }} registered {{ $regs->count() === 1 ? 'person' : 'people' }}</label>
                <button class="pp-btn pp-btn-ghost" style="color:var(--zp-red)"><i class="bi bi-x-circle"></i> Cancel event</button>
            </form>
            @if($regs->isEmpty())
                <form method="POST" action="{{ route('platform.hub.events.destroy', $e) }}" onsubmit="return confirm('Delete this event? This can\'t be undone.')" style="margin-top:.8rem">
                    @csrf @method('DELETE')<button class="pp-btn pp-btn-ghost" style="color:var(--zp-red)"><i class="bi bi-trash"></i> Delete event</button>
                </form>
            @endif
        </section>
    @endunless
@endif
@endsection
