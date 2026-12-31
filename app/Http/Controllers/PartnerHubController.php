<?php

namespace App\Http\Controllers;

use App\Models\Hub\HubCategory;
use App\Models\Hub\HubComment;
use App\Models\Hub\HubEvent;
use App\Models\Hub\HubFile;
use App\Models\Hub\HubMaterial;
use App\Models\Hub\HubRegistration;
use App\Models\Hub\HubSubscriber;
use App\Models\Partner;
use App\Services\Hub\HubNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Public partner hub, open to everyone (no sign-in):
 *   /partners/training   videos, guides, slides, templates
 *   /partners/events     training sessions, meetings, webinars, workshops
 *
 * Drafts and scheduled items are hidden; a ZamPayroll admin who is signed in
 * can preview them.
 */
class PartnerHubController extends Controller
{
    public function training(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $categories = HubCategory::ordered();
        $category = $categories->firstWhere('slug', (string) $request->query('category'));

        $materials = HubMaterial::query()->live()->with(['category', 'files'])
            ->when($category, fn ($w) => $w->where('category_id', $category->id))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', "%{$q}%")
                ->orWhere('summary', 'like', "%{$q}%")->orWhere('tags', 'like', "%{$q}%")->orWhere('body', 'like', "%{$q}%")))
            ->ordered()->get();

        $featured = ! $category && $q === '' ? $materials->firstWhere('pinned', true) : null;

        return view('hub.training', [
            'materials'  => $featured ? $materials->reject(fn ($m) => $m->id === $featured->id)->values() : $materials,
            'featured'   => $featured,
            'categories' => $categories->filter(fn ($c) => HubMaterial::query()->live()->where('category_id', $c->id)->exists())->values(),
            'category'   => $category,
            'q'          => $q,
            'nextEvent'  => HubEvent::query()->where('status', 'published')->upcoming()->withCount('registrations')->orderBy('starts_at')->first(),
        ]);
    }

    public function material(Request $request, HubMaterial $material)
    {
        $this->ensureVisible($material);

        if ($material->isLive() && ! $request->user()?->isPlatformAdmin()) {
            HubMaterial::query()->whereKey($material->id)->increment('views');
        }

        $material->load(['category', 'files']);

        return view('hub.material', [
            'm'        => $material,
            'comments' => $material->comments()->whereNull('parent_id')->where('status', 'approved')->with('replies')->orderBy('id')->get(),
            'related'  => HubMaterial::query()->live()->with('files')->where('id', '!=', $material->id)
                ->when($material->category_id, fn ($w) => $w->orderByRaw('category_id = ? desc', [$material->category_id]))
                ->ordered()->take(3)->get(),
            'preview'  => ! $material->isLive(),
        ]);
    }

    /** Uploaded video, streamed with range requests so it can be skipped through. */
    public function video(HubMaterial $material)
    {
        $this->ensureVisible($material);
        abort_unless($material->kind === 'video_file' && $material->video_path, 404);
        $disk = Storage::disk(config('hub.disk'));
        abort_unless($disk->exists($material->video_path), 404);

        return response()->file($disk->path($material->video_path), [
            'Content-Type' => $material->video_mime ?: 'video/mp4',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function cover(HubMaterial $material)
    {
        $this->ensureVisible($material);
        $disk = Storage::disk(config('hub.disk'));
        abort_unless($material->cover_path && $disk->exists($material->cover_path), 404);

        return response()->file($disk->path($material->cover_path), ['Cache-Control' => 'public, max-age=86400']);
    }

    /** A document, attachment or captions file. */
    public function file(HubFile $file)
    {
        $material = $file->material;
        $this->ensureVisible($material);
        abort_if($file->role === 'attachment' && ! $material->allow_downloads && ! request()->user()?->isPlatformAdmin(), 404);
        $disk = Storage::disk(config('hub.disk'));
        abort_unless($disk->exists($file->path), 404);

        if ($file->role === 'caption') {
            return response()->file($disk->path($file->path), ['Content-Type' => 'text/vtt; charset=utf-8']);
        }

        HubFile::query()->whereKey($file->id)->increment('downloads');
        $name = Str::slug(pathinfo($file->original_name, PATHINFO_FILENAME)) . '.' . $file->extension();

        return $file->opensInline() && ! request()->boolean('download')
            ? response()->file($disk->path($file->path), ['Content-Type' => $file->mime ?: 'application/octet-stream', 'Content-Disposition' => 'inline; filename="' . $name . '"'])
            : response()->download($disk->path($file->path), $name);
    }

    public function comment(Request $request, HubMaterial $material)
    {
        abort_unless($material->isLive() && $material->allow_comments, 404);

        if (filled($request->input('website'))) {   // spam trap, left empty by people
            return back()->with('hub_ok', 'Thanks! Your comment will appear once the ZamPayroll team has checked it.');
        }

        $data = $request->validate([
            'name'  => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190'],
            'body'  => ['required', 'string', 'min:2', 'max:2000'],
        ], ['body.required' => 'Write your comment or question.'], ['body' => 'comment']);

        HubComment::create($data + [
            'material_id' => $material->id,
            'status' => 'pending',
            'ip' => $request->ip(),
            'user_id' => $request->user()?->id,
        ]);

        return redirect(route('hub.material', $material) . '#comments')
            ->with('hub_ok', 'Thanks! Your comment will appear once the ZamPayroll team has checked it.');
    }

    public function events(Request $request)
    {
        $tab = $request->query('when') === 'past' ? 'past' : 'upcoming';
        $types = config('hub.event_types');
        $type = array_key_exists((string) $request->query('type'), $types) ? (string) $request->query('type') : null;

        $events = HubEvent::query()->visible()->withCount('registrations')->with('recording')
            ->when($tab === 'past', fn ($w) => $w->past()->orderByDesc('starts_at'), fn ($w) => $w->upcoming()->orderBy('starts_at'))
            ->when($type, fn ($w) => $w->where('type', $type))
            ->get();

        return view('hub.events', compact('events', 'tab', 'type', 'types'));
    }

    public function event(Request $request, HubEvent $event)
    {
        abort_unless($event->status !== 'draft' || $request->user()?->isPlatformAdmin(), 404);
        $event->loadCount('registrations')->load('recording');

        return view('hub.event', ['e' => $event, 'preview' => $event->status === 'draft']);
    }

    public function register(Request $request, HubEvent $event, HubNotifier $notifier)
    {
        abort_if($event->status === 'draft', 404);
        $event->loadCount('registrations');

        if (filled($request->input('website'))) {
            return back()->with('hub_ok', 'You\'re registered.');
        }

        $data = $request->validate([
            'name'         => ['required', 'string', 'max:120'],
            'email'        => ['required', 'email', 'max:190'],
            'phone'        => ['nullable', 'string', 'max:40'],
            'partner_code' => ['nullable', 'string', 'max:20'],
            'reminders'    => ['nullable', 'boolean'],
        ]);
        $email = mb_strtolower(trim($data['email']));

        $existing = $event->registrations()->where('email', $email)->first();
        if ($existing) {
            return redirect(route('hub.event', $event) . '#register')->with('hub_ok', 'You\'re already registered with ' . $email . '. Check your email for the details.');
        }
        if (! $event->canRegister()) {
            return redirect(route('hub.event', $event) . '#register')->with('hub_err', $event->isFull() ? 'Sorry, this event is full.' : 'Registration for this event is closed.');
        }

        $code = strtoupper(trim((string) ($data['partner_code'] ?? '')));
        $partner = $code !== '' ? Partner::query()->where('code', $code)->first() : null;

        $reg = HubRegistration::create([
            'event_id'     => $event->id,
            'name'         => $data['name'],
            'email'        => $email,
            'phone'        => $data['phone'] ?? null,
            'partner_code' => $code ?: null,
            'partner_id'   => $partner?->id,
            'reminders'    => $request->boolean('reminders'),
            'token'        => Str::random(40),
        ]);
        $reg->setRelation('event', $event);

        $notifier->registered($reg);

        return redirect(route('hub.event', $event) . '#register')
            ->with('hub_ok', 'You\'re registered! We\'ve emailed the details and a calendar invite to ' . $email . '.');
    }

    public function ics(HubEvent $event)
    {
        abort_if($event->status === 'draft', 404);

        return response($event->toIcs(), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . Str::limit($event->slug, 60, '') . '.ics"',
        ]);
    }

    /** All upcoming events in one calendar file. */
    public function icsAll()
    {
        $events = HubEvent::query()->where('status', 'published')->upcoming()->orderBy('starts_at')->get();
        $body = '';
        foreach ($events as $e) {
            $ics = $e->toIcs();
            $body .= substr($ics, strpos($ics, "BEGIN:VEVENT"), strpos($ics, "END:VCALENDAR") - strpos($ics, "BEGIN:VEVENT"));
        }
        $cal = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//ZamPayroll//Partner events//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n" . $body . "END:VCALENDAR\r\n";

        return response($cal, 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="zampayroll-partner-events.ics"']);
    }

    public function subscribe(Request $request)
    {
        if (filled($request->input('website'))) {
            return back()->with('hub_ok', 'Thanks! We\'ll email you when something new is posted.');
        }
        $data = $request->validate(['email' => ['required', 'email', 'max:190'], 'name' => ['nullable', 'string', 'max:120']],
            ['email.required' => 'Enter your email address.']);

        HubSubscriber::add($data['email'], $data['name'] ?? null, 'form', true);

        return redirect(url()->previous(route('hub.training')) . '#subscribe')
            ->with('hub_ok', 'Thanks! We\'ll email you when new training or an event is posted.');
    }

    public function unsubscribe(string $token)
    {
        $sub = HubSubscriber::query()->where('token', $token)->firstOrFail();
        if (! $sub->unsubscribed_at) {
            $sub->forceFill(['unsubscribed_at' => now()])->save();
        }

        return redirect()->route('hub.training')->with('hub_ok', 'You\'ve been unsubscribed. ' . $sub->email . ' won\'t get partner hub emails any more.');
    }

    private function ensureVisible(?HubMaterial $material): void
    {
        abort_unless($material && ($material->isLive() || request()->user()?->isPlatformAdmin()), 404);
    }
}
