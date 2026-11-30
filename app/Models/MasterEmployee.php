<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MasterEmployee extends Model
{
    protected $table = 'master_employees';

    protected $fillable = [
        'nik',
        'name',
        'job_title',
        'department',
        'site',
        'join_date',
    ];

    public function toFrontendArray(): array
    {
        return [
            'nik' => $this->nik,
            'name' => $this->name,
            'jobTitle' => $this->job_title ?? 'Staff',
            'department' => $this->department ?? 'Umum',
            'site' => $this->site ?? 'BAYAN',
            'joinDate' => $this->join_date ?? '',
        ];
    }
}
