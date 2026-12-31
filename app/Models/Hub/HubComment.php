<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Model;

/** A public comment on a training item. Shown only once an admin approves it. */
class HubComment extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_comments';

    protected $fillable = ['material_id', 'parent_id', 'name', 'email', 'body', 'status', 'is_team', 'user_id', 'ip'];

    protected $casts = ['is_team' => 'boolean'];

    public function material()
    {
        return $this->belongsTo(HubMaterial::class, 'material_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(self::class, 'parent_id')->where('status', 'approved')->orderBy('id');
    }

    public function hasLink(): bool
    {
        return (bool) preg_match('~(https?://|www\.|\.[a-z]{2,6}/)~i', $this->body);
    }

    /** "m•••@gmail.com" for the admin list. */
    public function maskedEmail(): string
    {
        if (! $this->email || ! str_contains($this->email, '@')) {
            return '';
        }
        [$user, $domain] = explode('@', $this->email, 2);

        return mb_substr($user, 0, 1) . '•••@' . $domain;
    }

    public function initials(): string
    {
        $words = preg_split('/\s+/', trim($this->name)) ?: [];

        return mb_strtoupper(mb_substr($words[0] ?? '?', 0, 1) . mb_substr($words[1] ?? '', 0, 1));
    }

    public static function pendingCount(): int
    {
        try {
            return static::query()->where('status', 'pending')->count();
        } catch (\Throwable) {
            return 0;   // before the migration has run
        }
    }
}
