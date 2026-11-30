<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\MasterEmployee;
use Illuminate\Support\Facades\Http;

class EmployeeController extends Controller
{
    public function getEmployees()
    {
        try {
            $employees = MasterEmployee::all()->map(fn($e) => $e->toFrontendArray())->values();
            return response()->json([
                'success' => true,
                'total' => $employees->count(),
                'employees' => $employees,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function bulkSave(Request $request)
    {
        try {
            $employees = $request->input('employees', []);
            if (!is_array($employees) || empty($employees)) {
                return response()->json(['success' => false, 'error' => 'Data karyawan tidak valid atau kosong'], 400);
            }

            $count = 0;
            foreach ($employees as $emp) {
                $nik = trim($emp['nik'] ?? $emp['Nik'] ?? $emp['NIK'] ?? '');
                $name = trim($emp['name'] ?? $emp['nama'] ?? $emp['Nama'] ?? '');
                if (!$nik || !$name) continue;

                MasterEmployee::updateOrCreate(
                    ['nik' => $nik],
                    [
                        'name' => $name,
                        'job_title' => trim($emp['jobTitle'] ?? $emp['jabatan'] ?? 'Staff'),
                        'department' => trim($emp['department'] ?? $emp['departemen'] ?? 'Umum'),
                        'site' => trim($emp['site'] ?? 'BAYAN'),
                        'join_date' => trim($emp['joinDate'] ?? $emp['masuk'] ?? ''),
                    ]
                );
                $count++;
            }

            return response()->json([
                'success' => true,
                'message' => "Berhasil memperbarui database master dengan {$count} karyawan",
                'total' => $count,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function syncSheet(Request $request)
    {
        try {
            $sheetUrl = $request->input('sheetUrl');
            if (!$sheetUrl) {
                return response()->json(['success' => false, 'error' => 'sheetUrl wajib diisi'], 400);
            }

            preg_match('/\/d\/([a-zA-Z0-9-_]+)/', $sheetUrl, $m);
            $sheetId = $m[1] ?? null;
            if (!$sheetId) {
                return response()->json(['success' => false, 'error' => 'Format URL Google Spreadsheet tidak valid'], 400);
            }

            preg_match('/[?&]gid=([0-9]+)/', $sheetUrl, $gm);
            $gid = $gm[1] ?? '0';

            $csvUrl = "https://docs.google.com/spreadsheets/d/{$sheetId}/export?format=csv&gid={$gid}";
            $res = Http::timeout(12)->get($csvUrl);
            if (!$res->successful()) {
                return response()->json(['success' => false, 'error' => 'Gagal mengunduh CSV dari Google Spreadsheet'], 400);
            }

            $lines = preg_split('/\r\n|\r|\n/', trim($res->body()));
            if (count($lines) < 2) {
                return response()->json(['success' => false, 'error' => 'Spreadsheet tidak berisi data karyawan'], 400);
            }

            $delimiter = str_contains($lines[0], "\t") ? "\t" : ",";
            $headers = array_map('strtoupper', array_map('trim', str_getcsv($lines[0], $delimiter)));

            $findIdx = function($keywords) use ($headers) {
                foreach ($headers as $idx => $h) {
                    foreach ($keywords as $kw) {
                        if (str_contains($h, $kw)) return $idx;
                    }
                }
                return -1;
            };

            $nikIdx = $findIdx(['NIK','NO INDUK','NOMOR INDUK','ID']);
            $namaIdx = $findIdx(['NAMA','NAME','KARYAWAN']);
            $jabatanIdx = $findIdx(['JABATAN','TITLE','POSITION','JOB']);
            $deptIdx = $findIdx(['DEPARTEMEN','DEPT','DEPARTMENT','DIVISI']);
            $siteIdx = $findIdx(['SITE','LOKASI','LOCATION']);
            $masukIdx = $findIdx(['MASUK','JOIN','TANGGAL','DATE']);

            $count = 0;
            for ($i = 1; $i < count($lines); $i++) {
                $row = str_getcsv($lines[$i], $delimiter);
                $nik = $nikIdx !== -1 ? ($row[$nikIdx] ?? null) : ($row[0] ?? null);
                $name = $namaIdx !== -1 ? ($row[$namaIdx] ?? null) : ($row[1] ?? null);
                if (!$nik || !$name) continue;

                MasterEmployee::updateOrCreate(
                    ['nik' => trim($nik)],
                    [
                        'name' => trim($name),
                        'job_title' => $jabatanIdx !== -1 ? trim($row[$jabatanIdx] ?? 'Staff') : 'Staff',
                        'department' => $deptIdx !== -1 ? trim($row[$deptIdx] ?? 'Umum') : 'Umum',
                        'site' => $siteIdx !== -1 ? trim($row[$siteIdx] ?? 'BAYAN') : 'BAYAN',
                        'join_date' => $masukIdx !== -1 ? trim($row[$masukIdx] ?? '') : '',
                    ]
                );
                $count++;
            }

            return response()->json([
                'success' => true,
                'message' => "Berhasil mengimpor {$count} karyawan dari Google Sheets",
                'total' => $count,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }
}
