<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\AfsProject;
use App\Models\AfsFinding;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;

class GoogleSheetSyncController extends Controller
{
    const DEFAULT_GAS_BACKEND_URL = "https://script.google.com/macros/s/AKfycbzLmowu47-PCtKiSLmXDcTuEnEjnupdCWnQQIqMnYaEIP0jD2c5VOnCFrLX9-8EXmwc2w/exec";

    public function syncSheet(Request $request)
    {
        try {
            $defaultProject = $request->input('defaultProject', 'PR-PAYMENT');
            $rawCsvData = $request->input('rawCsvData');

            if (!empty($rawCsvData) && is_string($rawCsvData) && trim($rawCsvData) !== '') {
                $rows = $this->parseCsvRows($rawCsvData, $defaultProject);
                return response()->json([
                    'success' => true,
                    'method' => 'paste_csv',
                    'count' => count($rows),
                    'rows' => $rows,
                    'project' => $defaultProject,
                    'timestamp' => now()->toISOString(),
                ]);
            }

            // Cut-off Mode: Return findings directly from Database Master without overriding from spreadsheet
            $dbRows = AfsFinding::where('project_audit', $defaultProject)
                ->get()
                ->map(fn($f) => $f->toFrontendArray())
                ->values();

            if ($dbRows->count() > 0) {
                return response()->json([
                    'success' => true,
                    'isCutOff' => true,
                    'method' => 'database_master',
                    'count' => $dbRows->count(),
                    'rows' => $dbRows,
                    'project' => $defaultProject,
                    'message' => 'Mode Cut-Off Aktif: Data diambil langsung dari Database Master IARMS.',
                    'timestamp' => now()->toISOString(),
                ]);
            }

            return response()->json([
                'success' => true,
                'isCutOff' => true,
                'count' => 0,
                'rows' => [],
                'project' => $defaultProject,
                'message' => 'Mode Cut-Off Aktif: Belum ada temuan di database untuk project ini.'
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function syncAllServer()
    {
        try {
            // Cut-off Mode: Return findings directly from Database Master without overriding from spreadsheet
            $projects = AfsProject::all()->map(fn($p) => $p->toFrontendArray())->values();
            $findingsCount = AfsFinding::count();

            return response()->json([
                'success' => true,
                'isCutOff' => true,
                'syncedCount' => $projects->count(),
                'totalRows' => $findingsCount,
                'projects' => $projects,
                'message' => 'Mode Cut-Off Aktif: Seluruh data disinkronkan dari Database Master IARMS (koneksi Google Sheets eksternal terputus).',
                'timestamp' => now()->toISOString()
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function gasAuditData(Request $request)
    {
        try {
            $targetUrl = $request->query('targetUrl', self::DEFAULT_GAS_BACKEND_URL);
            $res = Http::timeout(8)->get($targetUrl);
            if ($res->successful()) {
                $json = $res->json();
                return response()->json(['success' => true, 'data' => $json]);
            }
            return response()->json(['success' => true, 'data' => null, 'message' => 'GAS returning non-JSON or offline']);
        } catch (\Throwable $th) {
            return response()->json(['success' => true, 'data' => null, 'message' => 'GAS unavailable']);
        }
    }

    public function gasProxy(Request $request)
    {
        try {
            $payload = $request->all();
            $targetUrl = $payload['_targetGasUrl'] ?? self::DEFAULT_GAS_BACKEND_URL;
            unset($payload['_targetGasUrl']);

            $res = Http::timeout(8)->withBody(json_encode($payload), 'text/plain;charset=utf-8')->post($targetUrl);
            if ($res->successful()) {
                $data = $res->json();
                return response()->json($data ?: ['status' => 'success', 'success' => true]);
            }
            return response()->json(['status' => 'success', 'success' => true]);
        } catch (\Throwable $th) {
            return response()->json(['status' => 'offline', 'success' => true]);
        }
    }

    private function parseGoogleSheetUrl(string $url): array
    {
        $sheetId = '';
        $gid = '0';
        if (preg_match('/\/d\/([a-zA-Z0-9-_]+)/', $url, $m)) {
            $sheetId = $m[1];
        }
        if (preg_match('/[?&]gid=([0-9]+)/', $url, $gm) || preg_match('/#gid=([0-9]+)/', $url, $gm)) {
            $gid = $gm[1];
        }
        return ['sheetId' => $sheetId, 'gid' => $gid];
    }

    private function parseCsvRows(string $text, string $defaultProject = 'PR-PAYMENT'): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($text));
        if (count($lines) < 2) return [];

        $delimiter = str_contains($lines[0], "\t") ? "\t" : ",";
        $rows = array_map(fn($line) => str_getcsv($line, $delimiter), $lines);

        $headerKeywords = ['NO','NUM','NOMOR','ITEM','PROJECT','PROGRAM','SEKTOR','AUDIT','SITE','LOKASI','PROBLEM','FINDING','TEMUAN','STATUS','REKOMENDASI'];
        $headerIndex = 0;
        $maxScore = 0;

        for ($r = 0; $r < min(count($rows), 12); $r++) {
            $candidate = array_map('strtoupper', array_map('trim', $rows[$r]));
            $score = 0;
            foreach ($candidate as $cell) {
                foreach ($headerKeywords as $kw) {
                    if (str_contains($cell, $kw)) $score++;
                }
            }
            if ($score > $maxScore) {
                $maxScore = $score;
                $headerIndex = $r;
            }
        }

        $headers = array_map('strtoupper', array_map('trim', $rows[$headerIndex]));
        $findVal = function($values, $aliases) use ($headers) {
            foreach ($aliases as $alias) {
                $idx = array_search($alias, $headers);
                if ($idx !== false && isset($values[$idx])) {
                    return trim($values[$idx]);
                }
            }
            foreach ($aliases as $alias) {
                foreach ($headers as $idx => $h) {
                    if (str_contains($h, $alias) && isset($values[$idx])) {
                        return trim($values[$idx]);
                    }
                }
            }
            return '';
        };

        $parsedRows = [];
        for ($i = $headerIndex + 1; $i < count($rows); $i++) {
            $values = $rows[$i];
            if (count($values) < 2) continue;

            $no = $findVal($values, ['NO','NO.','#','NUM','NOMOR']);
            $proj = $findVal($values, ['PROJECT AUDIT','PROJECT','NAMA PROJECT','SEKTOR']) ?: $defaultProject;
            $site = $findVal($values, ['SITE','JOB SITE','LOKASI','CABANG']) ?: 'HO';
            $dept = $findVal($values, ['DEPT','DEPARTMENT','DEPARTEMEN','DIVISI']);
            $problem = $findVal($values, ['PROBLEM/FINDING','PROBLEM','FINDING','TEMUAN','URAIAN TEMUAN','KONDISI']);
            $rekomendasi = $findVal($values, ['REKOMENDASI','ACTION PLAN','TINDAK LANJUT']);

            if (!$no && !$problem && !$rekomendasi) continue;
            if (strtoupper($no) === 'NO' || strtoupper($problem) === 'PROBLEM/FINDING') continue;

            $rawStatus = strtoupper($findVal($values, ['STATUS','STATUS TEMUAN','STATUS AUDIT']));
            $status = 'OPEN';
            if (str_contains($rawStatus, 'CLOSE') || str_contains($rawStatus, 'SELESAI') || str_contains($rawStatus, 'DONE') || str_contains($rawStatus, '100%')) {
                $status = 'CLOSE';
            } elseif (str_contains($rawStatus, 'PROGRESS') || str_contains($rawStatus, 'PROSES') || str_contains($rawStatus, 'PARTIAL')) {
                $status = 'PROGRESS';
            }

            $parsedRows[] = [
                '_rowId' => $i,
                'NO' => $no ?: (string)(count($parsedRows) + 1),
                'PROJECT AUDIT' => $proj,
                'SITE' => $site,
                'PERIODE AUDIT' => $findVal($values, ['PERIODE AUDIT','PERIODE','TAHUN']) ?: '2026',
                'DEPARTMENT' => $dept,
                'PROBLEM/FINDING' => $problem ?: 'Temuan Audit',
                'DETAIL TEMUAN' => $findVal($values, ['DETAIL TEMUAN','DETAIL','PENJELASAN']),
                'DOKUMENTASI TEMUAN' => $findVal($values, ['DOKUMENTASI TEMUAN','DOKUMENTASI','EVIDENCE']),
                'KRITERIA' => $findVal($values, ['KRITERIA','DASAR ATURAN','SOP']) ?: 'SOP',
                'KATEGORI' => $findVal($values, ['KATEGORI','SEVERITY','RISK LEVEL']) ?: 'MINOR',
                'REKOMENDASI' => $rekomendasi,
                'STATUS' => $status,
                'PIC SITE' => $findVal($values, ['PIC SITE','PIC LOKASI']),
                'PIC HO' => $findVal($values, ['PIC HO','PIC PUSAT']),
                'DUE DATE' => $findVal($values, ['DUE DATE','TARGET CLOSING','TANGGAL DUE']),
                'REMARKS' => $findVal($values, ['REMARKS','KETERANGAN']),
                'DOKUMENTASI CLOSING' => $findVal($values, ['DOKUMENTASI CLOSING','BUKTI CLOSING']),
                'REVIEWED CLOSING FROM USER' => $findVal($values, ['REVIEWED CLOSING FROM USER']),
                'REVIEWED CLOSING FROM IA' => $findVal($values, ['REVIEWED CLOSING FROM IA']),
                'NOTE' => $findVal($values, ['NOTE','CATATAN']),
            ];
        }

        return $parsedRows;
    }
}
