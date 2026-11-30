<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\AfsProject;
use App\Models\AfsFinding;
use App\Models\RiskRegister;
use App\Models\AppState;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class AppStateController extends Controller
{
    public function getAppState()
    {
        try {
            $projects = AfsProject::all()->map(fn($p) => $p->toFrontendArray())->values();
            $customRows = AfsFinding::all()->map(fn($f) => $f->toFrontendArray())->values();
            $riskItems = RiskRegister::all()->map(fn($r) => $r->toFrontendArray())->values();

            $appStates = AppState::all()->pluck('value', 'key')->toArray();

            $lastUpdated = AppState::getVal('lastUpdated') ?? now()->toISOString();

            $defaultState = [
                'projectConfigs' => $projects,
                'customRows' => $customRows,
                'deletedKeys' => $appStates['deletedKeys'] ?? [],
                'trendExclusions' => $appStates['trendExclusions'] ?? [],
                'snapshots' => $appStates['snapshots'] ?? [],
                'riskRegisterItems' => $riskItems,
                'timeframeStages' => $appStates['timeframeStages'] ?? [],
                'timeframeMilestones' => $appStates['timeframeMilestones'] ?? [],
                'customMasterEmployees' => $appStates['customMasterEmployees'] ?? [],
                'iaMembers' => $appStates['iaMembers'] ?? [],
                'auditeeMenusConfig' => $appStates['auditeeMenusConfig'] ?? [],
                'registeredUsers' => $appStates['registeredUsers'] ?? [],
                'menuPermissions' => $appStates['menuPermissions'] ?? [],
                'dailyCutoffConfig' => $appStates['dailyCutoffConfig'] ?? null,
                'dailyCutoffLogs' => $appStates['dailyCutoffLogs'] ?? [],
                'evidenceSubmissions' => $appStates['evidenceSubmissions'] ?? [],
                'ermRisks' => $appStates['ermRisks'] ?? [],
                'ermKris' => $appStates['ermKris'] ?? [],
                'companyRiskProfileLink' => $appStates['companyRiskProfileLink'] ?? null,
                'companyRiskRegisterItems' => $appStates['companyRiskRegisterItems'] ?? [],
                'backupHistory' => $appStates['backupHistory'] ?? [],
                'menuStates' => $appStates['menuStates'] ?? [],
                'lastUpdated' => $lastUpdated,
            ];

            return response()->json([
                'success' => true,
                'state' => $defaultState,
            ]);
        } catch (\Throwable $th) {
            // Fallback to server_app_state.json if DB is not yet migrated
            $fallbackPath = base_path('server_app_state.json');
            if (file_exists($fallbackPath)) {
                $content = json_decode(file_get_contents($fallbackPath), true);
                return response()->json(['success' => true, 'state' => $content]);
            }
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function getAppStateStatus()
    {
        try {
            $projectCount = AfsProject::count();
            $findingCount = AfsFinding::count();
            $lastUpdated = AppState::getVal('lastUpdated') ?? now()->toISOString();
            $fingerprint = md5($projectCount . ':' . $findingCount . ':' . $lastUpdated);

            return response()->json([
                'success' => true,
                'lastUpdated' => $lastUpdated,
                'projectCount' => $projectCount,
                'findingCount' => $findingCount,
                'version' => $fingerprint,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function saveAppState(Request $request)
    {
        try {
            $data = $request->all();

            // 0. Merge and persist deletedKeys blacklist
            $existingDeletedKeys = (array)(AppState::getVal('deletedKeys') ?? []);
            $reqDeletedKeys = isset($data['deletedKeys']) && is_array($data['deletedKeys']) ? $data['deletedKeys'] : [];
            $allDeletedKeys = array_values(array_unique(array_filter(array_merge($existingDeletedKeys, $reqDeletedKeys))));

            // Ensure no active project or active project prefix is blacklisted in deletedKeys
            $activeProjectKeys = AfsProject::all()->map(function($p) {
                return strtoupper(trim($p->project_name) . '|' . trim($p->site_name) . '|' . trim($p->year));
            })->toArray();

            $allDeletedKeys = array_values(array_filter($allDeletedKeys, function($k) use ($activeProjectKeys) {
                $ku = strtoupper(trim($k));
                foreach ($activeProjectKeys as $ak) {
                    if ($ku === $ak || $ku === substr($ak, 0, (int)strrpos($ak, '|'))) {
                        return false;
                    }
                }
                return true;
            }));

            $deletedKeysUpper = array_map('strtoupper', $allDeletedKeys);
            AppState::setVal('deletedKeys', $allDeletedKeys);

            // 1. Save projects if present (skipping any blacklisted/deleted project)
            if (isset($data['projectConfigs']) && is_array($data['projectConfigs'])) {
                foreach ($data['projectConfigs'] as $p) {
                    $pName = trim($p['projectName'] ?? $p['defaultProject'] ?? $p['project'] ?? '');
                    $pSite = trim($p['siteName'] ?? $p['site'] ?? 'HEAD OFFICE');
                    $pYear = trim((string)($p['year'] ?? '2026'));
                    $canonicalId = strtoupper("{$pName}|{$pSite}" . ($pYear ? "|{$pYear}" : ""));
                    $id = !empty($p['id']) ? $p['id'] : $canonicalId;

                    // Skip resurrection of deleted projects
                    if (in_array(strtoupper($id), $deletedKeysUpper) || in_array($canonicalId, $deletedKeysUpper)) {
                        continue;
                    }

                    $existing = AfsProject::where('id', $id)
                        ->orWhere(function($q) use ($pName, $pSite, $pYear) {
                            $q->where('project_name', $pName)
                              ->where('site_name', $pSite)
                              ->where('year', $pYear);
                        })->first();

                    $sheetUrl = isset($p['sheetUrl']) && trim($p['sheetUrl']) !== ''
                        ? trim($p['sheetUrl'])
                        : ($existing?->sheet_url ?? '');

                    $lastSynced = null;
                    if (!empty($p['lastSyncedAt'])) {
                        try { $lastSynced = Carbon::parse($p['lastSyncedAt']); } catch (\Exception $e) {}
                    }

                    $targetId = $existing ? $existing->id : $id;

                    AfsProject::updateOrCreate(
                        ['id' => $targetId],
                        [
                            'project_name' => $pName ?: 'AUDIT',
                            'site_name' => $pSite ?: 'HEAD OFFICE',
                            'year' => $pYear ?: '2026',
                            'sheet_url' => $sheetUrl,
                            'status' => !empty($sheetUrl) ? 'synced' : ($p['status'] ?? $existing?->status ?? 'pending'),
                            'row_count' => isset($p['rowCount']) ? (int)$p['rowCount'] : ($existing?->row_count ?? 0),
                            'last_synced_at' => $lastSynced ?: ($existing?->last_synced_at ?: now()),
                            'meta' => array_diff_key($p, array_flip([
                                'id', 'projectName', 'siteName', 'year', 'sheetUrl', 'status', 'rowCount', 'lastSyncedAt'
                            ])),
                        ]
                    );
                }
            }

            // 2. Save customRows if present (skipping any orphaned finding of deleted projects)
            if (isset($data['customRows']) && is_array($data['customRows']) && count($data['customRows']) > 0) {
                $filteredRows = array_filter($data['customRows'], function($row) use ($deletedKeysUpper) {
                    $pName = trim($row['PROJECT AUDIT'] ?? '');
                    $pSite = trim($row['SITE'] ?? 'HEAD OFFICE');
                    $pYear = trim((string)($row['PERIODE AUDIT'] ?? '2026'));
                    $canonical = strtoupper("{$pName}|{$pSite}|{$pYear}");
                    return !in_array($canonical, $deletedKeysUpper);
                });

                DB::transaction(function() use ($filteredRows) {
                    DB::table('afs_findings')->truncate();
                    $chunks = array_chunk($filteredRows, 200);
                    $now = now();
                    foreach ($chunks as $chunk) {
                        $insertData = [];
                        foreach ($chunk as $row) {
                            $insertData[] = [
                                'row_id' => isset($row['_rowId']) ? (int)$row['_rowId'] : null,
                                'no' => (string)($row['NO'] ?? ''),
                                'project_audit' => $row['PROJECT AUDIT'] ?? null,
                                'site' => $row['SITE'] ?? 'HEAD OFFICE',
                                'periode_audit' => (string)($row['PERIODE AUDIT'] ?? '2026'),
                                'department' => $row['DEPARTMENT'] ?? null,
                                'problem_finding' => $row['PROBLEM/FINDING'] ?? null,
                                'detail_temuan' => $row['DETAIL TEMUAN'] ?? null,
                                'dokumentasi_temuan' => $row['DOKUMENTASI TEMUAN'] ?? null,
                                'kriteria' => $row['KRITERIA'] ?? 'SOP',
                                'kategori' => $row['KATEGORI'] ?? 'MINOR',
                                'rekomendasi' => $row['REKOMENDASI'] ?? null,
                                'status' => $row['STATUS'] ?? 'OPEN',
                                'pic_site' => $row['PIC SITE'] ?? null,
                                'pic_ho' => $row['PIC HO'] ?? null,
                                'due_date' => $row['DUE DATE'] ?? null,
                                'remarks' => $row['REMARKS'] ?? null,
                                'dokumentasi_closing' => $row['DOKUMENTASI CLOSING'] ?? null,
                                'reviewed_closing_user' => $row['REVIEWED CLOSING FROM USER'] ?? null,
                                'reviewed_closing_ia' => $row['REVIEWED CLOSING FROM IA'] ?? null,
                                'note' => $row['NOTE'] ?? null,
                                'raw_attributes' => json_encode($row),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                        AfsFinding::insert($insertData);
                    }
                });
            }

            // 3. Save other state attributes to app_states
            $stateKeys = [
                'trendExclusions', 'snapshots', 'timeframeStages',
                'timeframeMilestones', 'customMasterEmployees', 'iaMembers',
                'auditeeMenusConfig', 'registeredUsers', 'menuPermissions',
                'dailyCutoffConfig', 'dailyCutoffLogs', 'evidenceSubmissions',
                'ermRisks', 'ermKris', 'companyRiskProfileLink',
                'companyRiskRegisterItems', 'backupHistory', 'menuStates'
            ];

            foreach ($stateKeys as $key) {
                if (isset($data[$key])) {
                    AppState::setVal($key, $data[$key]);
                }
            }

            AppState::setVal('lastUpdated', now()->toISOString());

            // Keep server_app_state.json backup synced
            $fallbackPath = base_path('server_app_state.json');
            if (file_exists($fallbackPath)) {
                $current = json_decode(file_get_contents($fallbackPath), true) ?: [];
                $projects = AfsProject::all()->map(fn($p) => $p->toFrontendArray())->values()->toArray();
                $current['projectConfigs'] = $projects;
                $current['deletedKeys'] = $allDeletedKeys;
                if (isset($data['trendExclusions'])) {
                    $current['trendExclusions'] = $data['trendExclusions'];
                }
                $current['lastUpdated'] = now()->toISOString();
                file_put_contents($fallbackPath, json_encode($current, JSON_PRETTY_PRINT));
            }

            return $this->getAppState();
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }
}
