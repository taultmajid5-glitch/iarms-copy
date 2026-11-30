<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AfsProject extends Model
{
    protected $table = 'afs_projects';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'project_name',
        'site_name',
        'year',
        'sheet_url',
        'status',
        'row_count',
        'last_synced_at',
        'meta',
    ];

    protected $casts = [
        'row_count' => 'integer',
        'last_synced_at' => 'datetime',
        'meta' => 'array',
    ];

    public function findings()
    {
        return $this->hasMany(AfsFinding::class, 'project_audit', 'project_name');
    }

    /**
     * Format response to match frontend expectations
     */
    public function toFrontendArray(): array
    {
        return array_merge([
            'id' => $this->id,
            'projectName' => $this->project_name,
            'siteName' => $this->site_name,
            'year' => (string) $this->year,
            'sheetUrl' => $this->sheet_url ?? '',
            'rowCount' => $this->row_count ?? 0,
            'status' => $this->status ?? 'pending',
            'lastSyncedAt' => $this->last_synced_at ? $this->last_synced_at->toISOString() : null,
            'defaultProject' => $this->project_name,
            'project' => $this->project_name,
            'site' => $this->site_name,
        ], $this->meta ?? []);
    }
}
