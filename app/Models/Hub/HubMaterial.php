<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A training item: an uploaded video, a YouTube/Vimeo video, a document,
 * slides, an article or a web link.
 *
 * Live when status is "published" and published_at has passed; published with
 * a future published_at means scheduled.
 */
class HubMaterial extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_materials';

    public const KINDS = [
        'video_file' => 'Video file',
        'video_link' => 'Video link (YouTube, Vimeo)',
        'document'   => 'PDF or document',
        'slides'     => 'Slides',
        'article'    => 'Article',
        'link'       => 'Web link',
    ];

    /** Short label shown on cards. */
    public const BADGES = [
        'video_file' => 'Video', 'video_link' => 'Video', 'document' => 'Guide',
        'slides' => 'Slides', 'article' => 'Article', 'link' => 'Link',
    ];

    protected $fillable = ['category_id', 'kind', 'title', 'slug', 'summary', 'body', 'video_path', 'video_mime', 'video_size',
        'url', 'cover_path', 'duration', 'chapters', 'tags', 'status', 'published_at', 'pinned', 'sort',
        'allow_comments', 'allow_downloads', 'notify_email', 'notified_at', 'views', 'created_by', 'updated_by'];

    protected $casts = [
        'published_at' => 'datetime', 'notified_at' => 'datetime',
        'pinned' => 'boolean', 'allow_comments' => 'boolean', 'allow_downloads' => 'boolean', 'notify_email' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(HubCategory::class, 'category_id');
    }

    public function files()
    {
        return $this->hasMany(HubFile::class, 'material_id');
    }

    public function captions()
    {
        return $this->files()->where('role', 'caption')->orderByDesc('is_default')->orderBy('label');
    }

    public function attachments()
    {
        return $this->files()->where('role', 'attachment')->orderBy('id');
    }

    public function mainFile()
    {
        return $this->hasOne(HubFile::class, 'material_id')->where('role', 'main')->latestOfMany();
    }

    public function comments()
    {
        return $this->hasMany(HubComment::class, 'material_id');
    }

    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', 'published')->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    /** Pinned first, then the admin's order, then newest. */
    public function scopeOrdered(Builder $q): Builder
    {
        return $q->orderByDesc('pinned')->orderBy('sort')->orderByDesc('published_at')->orderByDesc('id');
    }

    public function isLive(): bool
    {
        return $this->status === 'published' && $this->published_at && $this->published_at->lte(now());
    }

    public function isScheduled(): bool
    {
        return $this->status === 'published' && $this->published_at && $this->published_at->isFuture();
    }

    /** draft | scheduled | published */
    public function state(): string
    {
        return $this->status !== 'published' ? 'draft' : ($this->isScheduled() ? 'scheduled' : 'published');
    }

    public function isVideo(): bool
    {
        return in_array($this->kind, ['video_file', 'video_link'], true);
    }

    public function badge(): string
    {
        return self::BADGES[$this->kind] ?? 'Item';
    }

    public function isNew(): bool
    {
        return $this->published_at && $this->published_at->gt(now()->subDays(14));
    }

    /** "9 min · captions", "PDF · 2.4 MB", "Article · 4 min read". */
    public function meta(): string
    {
        $bits = [];
        if ($this->isVideo()) {
            if ($this->duration) {
                $bits[] = $this->duration;
            }
            if ($this->relationLoaded('files') ? $this->files->where('role', 'caption')->isNotEmpty() : $this->captions()->exists()) {
                $bits[] = 'captions';
            }
        } elseif ($this->kind === 'article') {
            $bits[] = 'Article';
            $bits[] = max(1, (int) ceil(str_word_count(strip_tags((string) $this->body)) / 200)) . ' min read';
        } elseif ($this->kind === 'link') {
            $bits[] = parse_url((string) $this->url, PHP_URL_HOST) ?: 'Web link';
        } else {
            $main = $this->relationLoaded('files') ? $this->files->firstWhere('role', 'main') : $this->mainFile;
            if ($main) {
                $bits[] = $main->typeLabel();
                $bits[] = $main->sizeLabel();
            }
        }

        return implode(' · ', $bits);
    }

    /** Privacy-friendly embed address for a YouTube or Vimeo link, or null. */
    public function embedUrl(): ?string
    {
        return self::embedFor((string) $this->url);
    }

    public static function embedFor(string $url): ?string
    {
        if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,20})~', $url, $m)) {
            return 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?rel=0';
        }
        if (preg_match('~vimeo\.com/(?:video/)?(\d{5,12})~', $url, $m)) {
            return 'https://player.vimeo.com/video/' . $m[1];
        }

        return null;
    }

    /** Chapters as [['seconds' => 135, 'time' => '2:15', 'label' => 'Signing up']]. */
    public function chapterList(): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $this->chapters) as $line) {
            if (preg_match('/^\s*((?:\d{1,2}:)?\d{1,2}:\d{2})\s+[-–—]?\s*(.+)$/u', $line, $m)) {
                $parts = array_reverse(array_map('intval', explode(':', $m[1])));
                $secs = ($parts[0] ?? 0) + ($parts[1] ?? 0) * 60 + ($parts[2] ?? 0) * 3600;
                $out[] = ['seconds' => $secs, 'time' => $m[1], 'label' => trim($m[2])];
            }
        }

        return $out;
    }

    public function bodyHtml(): string
    {
        return $this->body ? Str::markdown($this->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]) : '';
    }

    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug(Str::limit($title, 180, '')) ?: 'item';
        $slug = $base;
        $i = 2;
        while (static::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }
}
