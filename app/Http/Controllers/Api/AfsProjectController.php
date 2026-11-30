<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\AfsProject;
use App\Models\AfsFinding;
use App\Models\AppState;
use Carbon\Carbon;

class AfsProjectController extends Controller
{
    public function getProjects()
    {
        try {
            $projects = AfsProject::all()->map(fn($p) => $p->toFrontendArray())->values();
            return response()->json([
                'success' => true,
                'count' => $projects->count(),
                'projects' => $projects,
                'afs_projects' => $projects,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function syncProjects(Request $request)
    {
        try {
            $projectsData = $request->all();
            if (!is_array($projectsData)) {
                return response()->json(['success' => false, 'error' => 'Data format must be an array'], 400);
            }

            foreach ($projectsData as $p) {
                $pName = trim($p['projectName'] ?? $p['defaultProject'] ?? $p['project'] ?? '');
                $pSite = trim($p['siteName'] ?? $p['site'] ?? 'HEAD OFFICE');
                $pYear = trim((string)($p['year'] ?? '2026'));
                $canonicalId = strtoupper("{$pName}|{$pSite}" . ($pYear ? "|{$pYear}" : ""));
                $id = !empty($p['id']) ? $p['id'] : $canonicalId;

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

            AppState::setVal('lastUpdated', now()->toISOString());
            $this->updateJsonBackup();

            return $this->getProjects();
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function saveProject(Request $request)
    {
        try {
            $p = $request->all();
            $pName = trim($p['projectName'] ?? $p['defaultProject'] ?? $p['project'] ?? '');
            $pSite = trim($p['siteName'] ?? $p['site'] ?? 'HEAD OFFICE');
            $pYear = trim((string)($p['year'] ?? '2026'));
            $canonicalId = strtoupper("{$pName}|{$pSite}" . ($pYear ? "|{$pYear}" : "|2026"));
            $id = $canonicalId;

            $isNew = $request->boolean('isNew');

            $existing = AfsProject::where('id', $canonicalId)
                ->orWhere(function($q) use ($pName, $pSite, $pYear) {
                    $q->where('project_name', $pName)
                      ->where('site_name', $pSite)
                      ->where('year', $pYear);
                })->first();

            // Jika input baru dan project dengan kombinasi nama, site, dan tahun sudah ada -> tolak dan gagalkan!
            if ($isNew && $existing) {
                return response()->json([
                    'success' => false,
                    'isDuplicate' => true,
                    'error' => 'Duplicate project',
                    'message' => "Project \"{$pName}\" untuk site \"{$pSite}\" tahun \"{$pYear}\" sudah terdaftar. Gunakan site atau tahun berbeda agar tidak tergabung."
                ], 409);
            }

            $sheetUrl = isset($p['sheetUrl']) && trim($p['sheetUrl']) !== ''
                ? trim($p['sheetUrl'])
                : ($existing?->sheet_url ?? '');

            $rowCount = isset($p['rowCount'])
                ? (int)$p['rowCount']
                : ($existing?->row_count ?? 0);

            $lastSynced = null;
            if (!empty($p['lastSyncedAt'])) {
                try { $lastSynced = Carbon::parse($p['lastSyncedAt']); } catch (\Exception $e) {}
            }

            $project = AfsProject::updateOrCreate(
                ['id' => $canonicalId],
                [
                    'project_name' => $pName ?: 'AUDIT',
                    'site_name' => $pSite ?: 'HEAD OFFICE',
                    'year' => $pYear ?: '2026',
                    'sheet_url' => $sheetUrl,
                    'status' => !empty($sheetUrl) ? 'synced' : ($p['status'] ?? $existing?->status ?? 'pending'),
                    'row_count' => $rowCount,
                    'last_synced_at' => $lastSynced ?: ($existing?->last_synced_at ?: now()),
                    'meta' => array_diff_key($p, array_flip([
                        'id', 'projectName', 'siteName', 'year', 'sheetUrl', 'status', 'rowCount', 'lastSyncedAt', 'isNew'
                    ])),
                ]
            );

            AppState::setVal('lastUpdated', now()->toISOString());
            $this->updateJsonBackup();

            return response()->json([
                'success' => true,
                'project' => $project->toFrontendArray(),
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function deleteProject(Request $request)
    {
        try {
            $id = $request->input('id');
            $pName = trim($request->input('project') ?? $request->input('projectName') ?? '');
            $pSite = trim($request->input('site') ?? $request->input('siteName') ?? '');
            $pYear = trim((string)($request->input('year') ?? ''));

            $targetProject = null;
            if ($id) {
                $targetProject = AfsProject::find($id);
            }
            if (!$targetProject && $pName && $pSite) {
                $q = AfsProject::where('project_name', $pName)->where('site_name', $pSite);
                if ($pYear) $q->where('year', $pYear);
                $targetProject = $q->first();
            }

            $deletedKeys = (array)(AppState::getVal('deletedKeys') ?? []);

            if ($targetProject) {
                $pName = $targetProject->project_name;
                $pSite = $targetProject->site_name;
                $pYear = $targetProject->year;
                $canonicalId = strtoupper("{$pName}|{$pSite}" . ($pYear ? "|{$pYear}" : ""));
                $deletedId = $targetProject->id;
                $deletedKeys[] = strtoupper($deletedId);
                $deletedKeys[] = $canonicalId;
                $targetProject->delete();
            } else if ($id) {
                $canonicalId = strtoupper($id);
                $deletedKeys[] = $canonicalId;
                AfsProject::where('id', $id)->delete();
            }
            if ($pName && $pSite) {
                $canonicalId = strtoupper("{$pName}|{$pSite}" . ($pYear ? "|{$pYear}" : ""));
                $deletedKeys[] = $canonicalId;
            }

            // Persist blacklist to prevent resurrection
            $deletedKeys = array_values(array_unique(array_filter($deletedKeys)));
            AppState::setVal('deletedKeys', $deletedKeys);

            // Remove corresponding findings strictly for this project + site + year
            if ($pName && $pSite) {
                $findingQuery = AfsFinding::where('project_audit', $pName)
                    ->where('site', $pSite);
                if ($pYear) {
                    $findingQuery->where(function($q) use ($pYear) {
                        $q->where('periode_audit', $pYear)
                          ->orWhere('periode_audit', 'LIKE', "%$pYear%");
                    });
                }
                $findingQuery->delete();
            }

            AppState::setVal('lastUpdated', now()->toISOString());
            $this->updateJsonBackup();

            return response()->json(['success' => true, 'message' => 'Project berhasil dihapus']);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function purgeProjects()
    {
        try {
            AfsProject::truncate();
            AfsFinding::truncate();
            AppState::setVal('deletedKeys', []);
            AppState::setVal('lastUpdated', now()->toISOString());
            $this->updateJsonBackup();

            return response()->json(['success' => true, 'message' => 'Semua project AFS telah di-reset']);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    private function updateJsonBackup(): void
    {
        try {
            $fallbackPath = base_path('server_app_state.json');
            if (file_exists($fallbackPath)) {
                $current = json_decode(file_get_contents($fallbackPath), true) ?: [];
                $projects = AfsProject::all()->map(fn($p) => $p->toFrontendArray())->values()->toArray();
                $current['projectConfigs'] = $projects;
                $current['deletedKeys'] = AppState::getVal('deletedKeys') ?? [];
                $current['lastUpdated'] = now()->toISOString();
                file_put_contents($fallbackPath, json_encode($current, JSON_PRETTY_PRINT));
            }
        } catch (\Throwable $e) {}
    }
}
