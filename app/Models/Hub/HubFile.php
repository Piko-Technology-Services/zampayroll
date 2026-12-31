<?php

namespace App\Models\Hub;

use App\Models\Concerns\UsesLandlordDatabase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A file of a training item: its main document, a captions track or an attachment. */
class HubFile extends Model
{
    use UsesLandlordDatabase;

    protected $table = 'hub_files';

    protected $fillable = ['material_id', 'role', 'label', 'lang', 'is_default', 'path', 'original_name', 'mime', 'size', 'downloads'];

    protected $casts = ['is_default' => 'boolean'];

    public function material()
    {
        return $this->belongsTo(HubMaterial::class, 'material_id');
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));
    }

    public function typeLabel(): string
    {
        return match ($this->extension()) {
            'pdf' => 'PDF', 'doc', 'docx' => 'Word', 'xls', 'xlsx', 'csv' => 'Excel',
            'ppt', 'pptx' => 'PowerPoint', 'vtt', 'srt' => 'Captions', 'zip' => 'ZIP',
            'png', 'jpg', 'jpeg', 'webp' => 'Picture',
            default => strtoupper($this->extension() ?: 'File'),
        };
    }

    public function sizeLabel(): string
    {
        $b = (int) $this->size;

        return $b >= 1048576 ? number_format($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
    }

    /** PDFs and pictures open in the browser; other files download. */
    public function opensInline(): bool
    {
        return in_array($this->extension(), ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'vtt'], true);
    }

    public function deleteStored(): void
    {
        Storage::disk(config('hub.disk'))->delete($this->path);
    }
}
