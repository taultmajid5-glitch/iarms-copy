<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AfsFinding extends Model
{
    protected $table = 'afs_findings';

    protected $fillable = [
        'row_id',
        'no',
        'project_audit',
        'site',
        'periode_audit',
        'department',
        'problem_finding',
        'detail_temuan',
        'dokumentasi_temuan',
        'kriteria',
        'kategori',
        'rekomendasi',
        'status',
        'pic_site',
        'pic_ho',
        'due_date',
        'remarks',
        'dokumentasi_closing',
        'reviewed_closing_user',
        'reviewed_closing_ia',
        'note',
        'raw_attributes',
    ];

    protected $casts = [
        'row_id' => 'integer',
        'raw_attributes' => 'array',
    ];

    /**
     * Format row exactly as frontend React expects
     */
    public function toFrontendArray(): array
    {
        $data = [
            '_rowId' => $this->row_id ?? $this->id,
            'NO' => (string) ($this->no ?? ''),
            'PROJECT AUDIT' => $this->project_audit ?? '',
            'SITE' => $this->site ?? 'HEAD OFFICE',
            'PERIODE AUDIT' => (string) ($this->periode_audit ?? '2026'),
            'PROBLEM/FINDING' => $this->problem_finding ?? '',
            'DETAIL TEMUAN' => $this->detail_temuan ?? '',
            'DOKUMENTASI TEMUAN' => $this->dokumentasi_temuan ?? '',
            'KRITERIA' => $this->kriteria ?? 'SOP',
            'KATEGORI' => $this->kategori ?? 'MINOR',
            'REKOMENDASI' => $this->rekomendasi ?? '',
            'STATUS' => $this->status ?? 'OPEN',
            'PIC SITE' => $this->pic_site ?? '',
            'PIC HO' => $this->pic_ho ?? '',
            'DUE DATE' => $this->due_date ?? '',
            'REMARKS' => $this->remarks ?? '',
            'DOKUMENTASI CLOSING' => $this->dokumentasi_closing ?? '',
            'REVIEWED CLOSING FROM USER' => $this->reviewed_closing_user ?? '',
            'REVIEWED CLOSING FROM IA' => $this->reviewed_closing_ia ?? '',
            'NOTE' => $this->note ?? '',
        ];

        if (!empty($this->department)) {
            $data['DEPARTMENT'] = $this->department;
        }

        if (is_array($this->raw_attributes)) {
            $data = array_merge($this->raw_attributes, $data);
        }

        return $data;
    }
}
