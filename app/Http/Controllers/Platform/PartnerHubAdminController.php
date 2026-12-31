<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Hub\HubCategory;
use App\Models\Hub\HubComment;
use App\Models\Hub\HubFile;
use App\Models\Hub\HubMaterial;
use App\Models\Hub\HubSubscriber;
use App\Services\Hub\HubNotifier;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin console → Partner hub: training materials, categories, comments and
 * subscribers. What is published here shows on /partners/training.
 */
class PartnerHubAdminController extends Controller
{
    /* ---------------------------------------------------------------- materials */

    public function index(Request $request)
    {
        $state = in_array($request->query('state'), ['published', 'scheduled', 'draft'], true) ? $request->query('state') : null;
        $q = trim((string) $request->query('q'));

        $materials = HubMaterial::query()->with('category')
            ->withCount(['comments', 'comments as pending_count' => fn ($w) => $w->where('status', 'pending')])
            ->when($q !== '', fn ($w) => $w->where('title', 'like', "%{$q}%"))
            ->when($state === 'draft', fn ($w) => $w->where('status', '!=', 'published'))
            ->when($state === 'scheduled', fn ($w) => $w->where('status', 'published')->where('published_at', '>', now()))
            ->when($state === 'published', fn ($w) => $w->live())
            ->ordered()->get();

        return view('platform.hub.materials', array_merge($this->tabCounts(), compact('materials', 'state', 'q')));
    }

    public function create(Request $request, HubNotifier $notifier)
    {
        $m = new HubMaterial(['kind' => $request->query('kind', 'video_file'), 'allow_comments' => true, 'allow_downloads' => true, 'notify_email' => true]);

        return view('platform.hub.material-form', $this->formData($m, $notifier));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, null);
        $m = new HubMaterial();
        $this->fill($m, $data, $request);
        $m->slug = HubMaterial::uniqueSlug($m->title);
        $m->created_by = $request->user()->id;
        $m->save();
        $this->storeFiles($m, $request);

        Audit::record('hub.material.created', $m, "Partner hub: added \"{$m->title}\" ({$m->state()})", [], null);

        return $this->done($request, route('platform.hub.materials.edit', $m), $this->savedMessage($m));
    }

    public function edit(HubMaterial $material, HubNotifier $notifier)
    {
        $material->load(['files', 'category']);

        return view('platform.hub.material-form', $this->formData($material, $notifier));
    }

    public function update(Request $request, HubMaterial $material)
    {
        $data = $this->validated($request, $material);
        $before = $material->state();
        $this->fill($material, $data, $request);
        $material->save();
        $this->storeFiles($material, $request);

        Audit::record('hub.material.updated', $material, "Partner hub: updated \"{$material->title}\" ({$before} → {$material->state()})", [], null);

        return $this->done($request, route('platform.hub.materials.edit', $material), $this->savedMessage($material));
    }

    public function destroy(HubMaterial $material)
    {
        $disk = Storage::disk(config('hub.disk'));
        $material->files->each->deleteStored();
        foreach (array_filter([$material->video_path, $material->cover_path]) as $p) {
            $disk->delete($p);
        }
        $title = $material->title;
        $material->delete();
        Audit::record('hub.material.deleted', null, "Partner hub: deleted \"{$title}\"", [], null);

        return redirect()->route('platform.hub.materials')->with('success', "Deleted \"{$title}\".");
    }

    public function destroyFile(HubFile $file)
    {
        $m = $file->material;
        $file->deleteStored();
        $file->delete();
        if ($file->role === 'caption' && $file->is_default) {
            $m->captions()->first()?->forceFill(['is_default' => true])->save();
        }
        Audit::record('hub.file.deleted', $m, "Partner hub: removed {$file->original_name} from \"{$m->title}\"", [], null);

        return back()->with('success', 'Removed ' . $file->original_name . '.');
    }

    public function defaultCaption(HubFile $file)
    {
        abort_unless($file->role === 'caption', 404);
        $file->material->files()->where('role', 'caption')->update(['is_default' => false]);
        $file->forceFill(['is_default' => true])->save();

        return back()->with('success', $file->label . ' captions now show by default.');
    }

    /* --------------------------------------------------------------- categories */

    public function categories()
    {
        return view('platform.hub.categories', array_merge($this->tabCounts(), [
            'categories' => HubCategory::query()->withCount('materials')->orderBy('sort')->orderBy('name')->get(),
        ]));
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'sort' => ['nullable', 'integer', 'min:0', 'max:100000']]);
        $slug = Str::slug($data['name']) ?: 'category';
        $base = $slug;
        $i = 2;
        while (HubCategory::query()->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }
        $c = HubCategory::create(['name' => $data['name'], 'slug' => $slug, 'sort' => $data['sort'] ?? ((int) HubCategory::max('sort') + 10)]);
        Audit::record('hub.category.created', $c, "Partner hub: added category {$c->name}", [], null);

        return back()->with('success', "Added {$c->name}.");
    }

    public function updateCategory(Request $request, HubCategory $category)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'sort' => ['nullable', 'integer', 'min:0', 'max:100000']]);
        $category->update(['name' => $data['name'], 'sort' => $data['sort'] ?? $category->sort]);

        return back()->with('success', "Saved {$category->name}.");
    }

    public function destroyCategory(HubCategory $category)
    {
        $name = $category->name;
        $category->delete();   // its materials stay, without a category
        Audit::record('hub.category.deleted', null, "Partner hub: deleted category {$name}", [], null);

        return back()->with('success', "Deleted {$name}. Its materials are kept, without a category.");
    }

    /* ----------------------------------------------------------------- comments */

    public function comments(Request $request)
    {
        $status = in_array($request->query('status'), ['approved', 'hidden'], true) ? $request->query('status') : 'pending';

        return view('platform.hub.comments', array_merge($this->tabCounts(), [
            'status'   => $status,
            'comments' => HubComment::query()->with(['material', 'parent'])->where('status', $status)
                ->orderBy($status === 'pending' ? 'id' : 'updated_at', $status === 'pending' ? 'asc' : 'desc')->paginate(40)->withQueryString(),
        ]));
    }

    public function commentAction(Request $request, HubComment $comment)
    {
        $action = (string) $request->input('action');

        if ($action === 'approve' || $action === 'reply') {
            $comment->forceFill(['status' => 'approved'])->save();
        }
        if ($action === 'reply') {
            $body = $request->validate(['reply' => ['required', 'string', 'max:2000']], ['reply.required' => 'Write your reply.'])['reply'];
            HubComment::create([
                'material_id' => $comment->material_id,
                'parent_id'   => $comment->parent_id ?: $comment->id,
                'name'        => 'ZamPayroll',
                'body'        => $body,
                'status'      => 'approved',
                'is_team'     => true,
                'user_id'     => $request->user()->id,
            ]);
        }
        if ($action === 'hide') {
            $comment->forceFill(['status' => 'hidden'])->save();
        }
        if ($action === 'delete') {
            $comment->delete();

            return back()->with('success', 'Comment deleted.');
        }

        return back()->with('success', match ($action) {
            'approve' => 'Approved. It now shows on the page.',
            'reply'   => 'Approved and replied.',
            'hide'    => 'Hidden.',
            default   => 'Saved.',
        });
    }

    /* -------------------------------------------------------------- subscribers */

    public function subscribers(Request $request, HubNotifier $notifier)
    {
        $q = trim((string) $request->query('q'));
        $list = HubSubscriber::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('email', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%")))
            ->orderByRaw('unsubscribed_at is not null')->latest('id');

        if ($request->query('export') === 'csv') {
            $rows = $list->get();
            $out = fopen('php://temp', 'r+');
            fputcsv($out, ['Email', 'Name', 'Phone', 'Source', 'Subscribed', 'Unsubscribed']);
            foreach ($rows as $s) {
                fputcsv($out, [$s->email, $s->name, $s->phone, $s->source, $s->created_at?->format('Y-m-d'), $s->unsubscribed_at?->format('Y-m-d')]);
            }
            rewind($out);

            return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="partner-hub-subscribers.csv"']);
        }

        return view('platform.hub.subscribers', array_merge($this->tabCounts(), [
            'subscribers' => $list->paginate(50)->withQueryString(),
            'q'           => $q,
            'audience'    => $notifier->audienceCount(),
        ]));
    }

    public function subscriberAction(Request $request)
    {
        $action = (string) $request->input('action');
        if ($action === 'add') {
            $data = $request->validate(['email' => ['required', 'email', 'max:190'], 'name' => ['nullable', 'string', 'max:120']]);
            HubSubscriber::add($data['email'], $data['name'] ?? null, 'form', true);

            return back()->with('success', 'Added ' . $data['email'] . '.');
        }
        $sub = HubSubscriber::query()->findOrFail((int) $request->input('id'));
        $sub->forceFill(['unsubscribed_at' => $action === 'resubscribe' ? null : now()])->save();

        return back()->with('success', $action === 'resubscribe' ? "{$sub->email} will get emails again." : "{$sub->email} won't get emails any more.");
    }

    /* ------------------------------------------------------------------ helpers */

    /** The form uploads big videos in the background (with a progress bar) and then follows this address. */
    private function done(Request $request, string $url, string $message)
    {
        session()->flash('success', $message);

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect($url);
    }

    public function tabCounts(): array
    {
        return [
            'countMaterials' => HubMaterial::query()->count(),
            'countEvents'    => \App\Models\Hub\HubEvent::query()->count(),
            'countPending'   => HubComment::pendingCount(),
            'countSubs'      => HubSubscriber::query()->active()->count(),
        ];
    }

    private function formData(HubMaterial $m, HubNotifier $notifier): array
    {
        return array_merge($this->tabCounts(), [
            'm'          => $m,
            'categories' => HubCategory::ordered(),
            'languages'  => config('hub.caption_languages'),
            'audience'   => $notifier->audienceCount(),
            'tz'         => config('hub.timezone'),
            'maxVideoMb' => config('hub.max_video_mb'),
            'maxFileMb'  => config('hub.max_file_mb'),
            'phpLimitMb' => $this->phpUploadLimitMb(),
        ]);
    }

    private function validated(Request $request, ?HubMaterial $m): array
    {
        $kind = (string) $request->input('kind');
        $video = 'max:' . (config('hub.max_video_mb') * 1024);
        $file = 'max:' . (config('hub.max_file_mb') * 1024);
        $hasMain = $m && $m->kind === $kind && $m->files()->where('role', 'main')->exists();
        $hasVideo = $m && $m->kind === 'video_file' && $m->video_path;

        return $request->validate([
            'kind'           => ['required', Rule::in(array_keys(HubMaterial::KINDS))],
            'title'          => ['required', 'string', 'max:200'],
            'summary'        => ['nullable', 'string', 'max:300'],
            'category_id'    => ['nullable', 'integer', Rule::exists(HubCategory::class, 'id')],
            'body'           => [$kind === 'article' ? 'required' : 'nullable', 'string', 'max:100000'],
            'url'            => [in_array($kind, ['video_link', 'link'], true) ? 'required' : 'nullable', 'url', 'max:500',
                function ($attr, $value, $fail) use ($kind) {
                    if ($kind === 'video_link' && $value && ! HubMaterial::embedFor($value)) {
                        $fail('Use a YouTube or Vimeo link (for other videos, upload the file instead).');
                    }
                }],
            'video'          => [$kind === 'video_file' && ! $hasVideo ? 'required' : 'nullable', 'file', 'mimetypes:video/mp4,video/webm,video/quicktime,video/x-m4v', $video],
            'main_file'      => [in_array($kind, ['document', 'slides'], true) && ! $hasMain ? 'required' : 'nullable', 'file',
                'mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,csv,txt,zip,png,jpg,jpeg', $file],
            'cover'          => ['nullable', 'image', 'max:5120'],
            'duration'       => ['nullable', 'string', 'max:20', 'regex:/^(\d{1,2}:)?\d{1,2}:\d{2}$/'],
            'chapters'       => ['nullable', 'string', 'max:5000'],
            'tags'           => ['nullable', 'string', 'max:300'],
            'publish'        => ['required', Rule::in(['draft', 'now', 'schedule'])],
            'publish_at'     => ['nullable', 'required_if:publish,schedule', 'date_format:Y-m-d\TH:i'],
            'sort'           => ['nullable', 'integer', 'min:-100000', 'max:100000'],
            'captions'       => ['nullable', 'array', 'max:10'],
            'captions.*'     => ['file', 'max:2048', function ($attr, $value, $fail) {
                if (! $value instanceof UploadedFile || ! in_array(strtolower($value->getClientOriginalExtension()), ['vtt', 'srt'], true)) {
                    $fail('Captions must be a .vtt or .srt file.');
                }
            }],
            'caption_lang'   => ['nullable', 'array'],
            'caption_lang.*' => ['nullable', Rule::in(array_keys(config('hub.caption_languages')))],
            'attachments'    => ['nullable', 'array', 'max:10'],
            'attachments.*'  => ['file', 'mimes:pdf,doc,docx,ppt,pptx,xls,xlsx,csv,txt,zip,png,jpg,jpeg,vtt,srt', $file],
        ], [
            'video.required'     => 'Choose the video file to upload.',
            'video.mimetypes'    => 'The video must be MP4, WebM or MOV.',
            'video.max'          => 'The video is larger than ' . config('hub.max_video_mb') . ' MB.',
            'video.uploaded'     => 'The video didn\'t upload. It may be larger than the server allows (' . $this->phpUploadLimitMb() . ' MB).',
            'main_file.required' => 'Choose the file to upload.',
            'publish_at.required_if' => 'Choose when it goes live.',
            'duration.regex'     => 'Write the length as minutes:seconds, e.g. 18:40.',
            'url.required'       => 'Paste the link.',
        ]);
    }

    private function fill(HubMaterial $m, array $data, Request $request): void
    {
        $m->fill([
            'kind'            => $data['kind'],
            'title'           => $data['title'],
            'summary'         => $data['summary'] ?? null,
            'category_id'     => $data['category_id'] ?? null,
            'body'            => $data['body'] ?? null,
            'url'             => in_array($data['kind'], ['video_link', 'link'], true) ? $data['url'] : null,
            'duration'        => $data['duration'] ?? null,
            'chapters'        => in_array($data['kind'], ['video_file', 'video_link'], true) ? ($data['chapters'] ?? null) : null,
            'tags'            => $data['tags'] ?? null,
            'sort'            => (int) ($data['sort'] ?? 0),
            'pinned'          => $request->boolean('pinned'),
            'allow_comments'  => $request->boolean('allow_comments'),
            'allow_downloads' => $request->boolean('allow_downloads'),
            'notify_email'    => $request->boolean('notify_email'),
            'updated_by'      => $request->user()->id,
        ]);

        if ($data['publish'] === 'draft') {
            $m->status = 'draft';
        } elseif ($data['publish'] === 'now') {
            $m->status = 'published';
            if (! $m->published_at || $m->published_at->isFuture() || $m->getOriginal('status') !== 'published') {
                $m->published_at = now();
            }
        } else {
            $m->status = 'published';
            $m->published_at = Carbon::createFromFormat('Y-m-d\TH:i', $data['publish_at'], config('hub.timezone'))->utc();
        }

        $disk = Storage::disk(config('hub.disk'));
        if ($request->hasFile('cover')) {
            if ($m->cover_path) {
                $disk->delete($m->cover_path);
            }
            $m->cover_path = $request->file('cover')->store('hub/covers', config('hub.disk'));
        }
        if ($data['kind'] === 'video_file' && $request->hasFile('video')) {
            if ($m->video_path) {
                $disk->delete($m->video_path);
            }
            $v = $request->file('video');
            $m->video_path = $v->storeAs('hub/videos', Str::random(32) . '.' . (strtolower($v->getClientOriginalExtension()) ?: 'mp4'), config('hub.disk'));
            $m->video_mime = $v->getMimeType();
            $m->video_size = $v->getSize();
        }
    }

    private function storeFiles(HubMaterial $m, Request $request): void
    {
        $disk = config('hub.disk');

        if ($request->hasFile('main_file')) {
            $m->files()->where('role', 'main')->get()->each(function (HubFile $f) {
                $f->deleteStored();
                $f->delete();
            });
            $this->saveFile($m, $request->file('main_file'), 'main', null, null, $disk);
        }

        $langs = (array) $request->input('caption_lang', []);
        foreach ((array) $request->file('captions', []) as $i => $upload) {
            $code = $langs[$i] ?? 'en';
            $label = config('hub.caption_languages.' . $code, strtoupper($code));
            $old = $m->files()->where('role', 'caption')->where('lang', $code)->first();
            $wasDefault = $old?->is_default;
            if ($old) {
                $old->deleteStored();
                $old->delete();
            }
            $vtt = $this->toVtt((string) file_get_contents($upload->getRealPath()));
            $path = 'hub/captions/' . Str::random(32) . '.vtt';
            Storage::disk($disk)->put($path, $vtt);
            $m->files()->create([
                'role' => 'caption', 'label' => $label, 'lang' => $code,
                'is_default' => $wasDefault || ! $m->files()->where('role', 'caption')->where('is_default', true)->exists(),
                'path' => $path, 'original_name' => pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME) . '.vtt',
                'mime' => 'text/vtt', 'size' => strlen($vtt),
            ]);
        }

        foreach ((array) $request->file('attachments', []) as $upload) {
            $this->saveFile($m, $upload, 'attachment', pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME), null, $disk);
        }
    }

    private function saveFile(HubMaterial $m, UploadedFile $upload, string $role, ?string $label, ?string $lang, string $disk): HubFile
    {
        $ext = strtolower($upload->getClientOriginalExtension());
        $path = $upload->storeAs('hub/files', Str::random(32) . ($ext ? '.' . $ext : ''), $disk);

        return $m->files()->create([
            'role' => $role, 'label' => $label, 'lang' => $lang, 'path' => $path,
            'original_name' => $upload->getClientOriginalName(), 'mime' => $upload->getMimeType(), 'size' => $upload->getSize(),
        ]);
    }

    /** Browsers only play WebVTT captions, so .srt files are converted on upload. */
    private function toVtt(string $text): string
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', str_replace("\r\n", "\n", $text));
        if (str_starts_with(ltrim($text), 'WEBVTT')) {
            return $text;
        }
        $text = preg_replace('/(\d{2}:\d{2}:\d{2}),(\d{3})/', '$1.$2', $text);

        return "WEBVTT\n\n" . trim($text) . "\n";
    }

    private function savedMessage(HubMaterial $m): string
    {
        return match ($m->state()) {
            'draft'     => 'Saved as a draft. Only admins can see it.',
            'scheduled' => 'Scheduled for ' . $m->published_at->copy()->timezone(config('hub.timezone'))->format('D j M Y, H:i') . '.'
                . ($m->notify_email && ! $m->notified_at ? ' The email goes out when it goes live.' : ''),
            default     => 'Saved. It\'s live on the training page.'
                . ($m->notify_email && ! $m->notified_at ? ' The email to partners and subscribers goes out within 5 minutes.' : ''),
        };
    }

    private function phpUploadLimitMb(): int
    {
        $toMb = function (string $v): int {
            $v = trim($v);
            $n = (int) $v;

            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1024, 'm' => $n, 'k' => (int) ceil($n / 1024), default => (int) ceil($n / 1048576),
            };
        };

        return min($toMb((string) ini_get('upload_max_filesize')), $toMb((string) ini_get('post_max_size')) ?: PHP_INT_MAX);
    }
}
