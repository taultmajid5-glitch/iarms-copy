<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\AfsProject;
use App\Models\AfsFinding;
use App\Models\RiskRegister;
use App\Models\MasterEmployee;
use App\Models\AppState;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class MigrateStateJsonToDatabase extends Command
{
    protected $signature = 'iarms:migrate-json {--database= : Specify database connection} {--force : Overwrite existing database records}';
    protected $description = 'Migrate data from server_app_state.json and employeeMasterData.json into PostgreSQL/relational database';

    public function handle(): int
    {
        $dbConn = $this->option('database');
        if ($dbConn) {
            DB::setDefaultConnection($dbConn);
        }
        $statePath = base_path('server_app_state.json');
        if (!file_exists($statePath)) {
            $this->error("File server_app_state.json tidak ditemukan di {$statePath}");
            return 1;
        }

        $this->info("Membaca server_app_state.json...");
        $raw = file_get_contents($statePath);
        $state = json_decode($raw, true);

        if (!$state) {
            $this->error("Format JSON tidak valid.");
            return 1;
        }

        DB::beginTransaction();
        try {
            // 1. Projects
            $projectConfigs = $state['projectConfigs'] ?? [];
            $this->info("Memigrasikan " . count($projectConfigs) . " data Projects...");
            foreach ($projectConfigs as $p) {
                $pName = trim($p['projectName'] ?? $p['defaultProject'] ?? $p['project'] ?? '');
                $pSite = trim($p['siteName'] ?? $p['site'] ?? 'HEAD OFFICE');
                $pYear = trim((string)($p['year'] ?? '2026'));
                $id = $p['id'] ?? strtoupper("{$pName}|{$pSite}" . ($pYear ? "|{$pYear}" : ""));

                $lastSynced = null;
                if (!empty($p['lastSyncedAt'])) {
                    try {
                        $lastSynced = Carbon::parse($p['lastSyncedAt']);
                    } catch (\Exception $e) {}
                }

                AfsProject::updateOrCreate(
                    ['id' => $id],
                    [
                        'project_name' => $pName ?: 'AUDIT',
                        'site_name' => $pSite ?: 'HEAD OFFICE',
                        'year' => $pYear ?: '2026',
                        'sheet_url' => $p['sheetUrl'] ?? '',
                        'status' => $p['status'] ?? 'pending',
                        'row_count' => (int)($p['rowCount'] ?? 0),
                        'last_synced_at' => $lastSynced,
                        'meta' => array_diff_key($p, array_flip([
                            'id', 'projectName', 'siteName', 'year', 'sheetUrl', 'status', 'rowCount', 'lastSyncedAt'
                        ])),
                    ]
                );
            }

            // 2. Findings (customRows)
            $customRows = $state['customRows'] ?? [];
            $this->info("Memigrasikan " . count($customRows) . " data Temuan Audit (Findings)...");
            
            // Chunk insertion for performance
            $chunks = array_chunk($customRows, 200);
            foreach ($chunks as $chunkIndex => $chunk) {
                $insertData = [];
                $now = now();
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

            // 3. Risk Register Items
            $riskItems = $state['riskRegisterItems'] ?? [];
            if (!empty($riskItems)) {
                $this->info("Memigrasikan " . count($riskItems) . " data Risk Register...");
                foreach ($riskItems as $r) {
                    $riskNumber = $r['riskNumber'] ?? $r['code'] ?? $r['id'] ?? null;
                    if (!$riskNumber) continue;

                    RiskRegister::updateOrCreate(
                        ['risk_number' => $riskNumber],
                        [
                            'code' => $r['code'] ?? $riskNumber,
                            'site' => $r['site'] ?? '',
                            'department' => $r['department'] ?? '',
                            'company_objective' => $r['companyObjective'] ?? '',
                            'kpi_objective' => $r['kpiObjective'] ?? '',
                            'business_process' => $r['businessProcess'] ?? '',
                            'activity' => $r['activity'] ?? '',
                            'risk_description' => $r['riskDescription'] ?? '',
                            'top10_risk' => $r['top10Risk'] ?? '',
                            'executive_category' => $r['executiveCategory'] ?? '',
                            'loss_event' => $r['lossEvent'] ?? '',
                            'inherent_notes' => $r['inherentNotes'] ?? '',
                            'inherent_worst_case' => $r['inherentWorstCase'] ?? '',
                            'inherent_fin_impact' => $r['inherentFinImpact'] ?? '',
                            'inherent_impact' => $r['inherentImpact'] ?? '',
                            'inherent_likelihood' => $r['inherentLikelihood'] ?? '',
                            'inherent_risk_level' => $r['inherentRiskLevel'] ?? 'Medium',
                            'control_description' => $r['controlDescription'] ?? '',
                            'control_status' => $r['controlStatus'] ?? '',
                            'control_effectiveness' => $r['controlEffectiveness'] ?? '',
                            'residual_notes' => $r['residualNotes'] ?? '',
                            'residual_worst_case' => $r['residualWorstCase'] ?? '',
                            'residual_fin_impact' => $r['residualFinImpact'] ?? '',
                            'residual_impact' => $r['residualImpact'] ?? '',
                            'residual_likelihood' => $r['residualLikelihood'] ?? '',
                            'residual_risk_level' => $r['residualRiskLevel'] ?? 'Low',
                            'treatment_plan' => $r['treatmentPlan'] ?? '',
                            'pic' => $r['pic'] ?? '',
                            'due_date' => $r['dueDate'] ?? '',
                            'expected_impact' => $r['expectedImpact'] ?? '',
                            'expected_likelihood' => $r['expectedLikelihood'] ?? '',
                            'expected_risk_level' => $r['expectedRiskLevel'] ?? '',
                            'raw_data' => $r,
                        ]
                    );
                }
            }

            // 4. Employees
            $empPath = base_path('src/data/employeeMasterData.json');
            if (file_exists($empPath)) {
                $rawEmp = file_get_contents($empPath);
                $employees = json_decode($rawEmp, true) ?: [];
                $this->info("Memigrasikan " . count($employees) . " Master Employees...");
                foreach ($employees as $e) {
                    $nik = trim($e['nik'] ?? $e['Nik'] ?? $e['NIK'] ?? '');
                    $name = trim($e['name'] ?? $e['nama'] ?? $e['Nama'] ?? '');
                    if (!$nik || !$name) continue;

                    MasterEmployee::updateOrCreate(
                        ['nik' => $nik],
                        [
                            'name' => $name,
                            'job_title' => trim($e['jobTitle'] ?? $e['jabatan'] ?? 'Staff'),
                            'department' => trim($e['department'] ?? $e['departemen'] ?? 'Umum'),
                            'site' => trim($e['site'] ?? 'BAYAN'),
                            'join_date' => trim($e['joinDate'] ?? $e['masuk'] ?? ''),
                        ]
                    );
                }
            }

            // 5. Store other state fields into app_states
            $otherKeys = [
                'deletedKeys', 'trendExclusions', 'snapshots', 'timeframeStages',
                'timeframeMilestones', 'customMasterEmployees', 'iaMembers',
                'auditeeMenusConfig', 'registeredUsers', 'menuPermissions',
                'dailyCutoffConfig', 'dailyCutoffLogs', 'evidenceSubmissions',
                'ermRisks', 'ermKris', 'companyRiskProfileLink',
                'companyRiskRegisterItems', 'backupHistory', 'menuStates', 'lastUpdated'
            ];

            foreach ($otherKeys as $k) {
                if (isset($state[$k])) {
                    AppState::setVal($k, $state[$k]);
                }
            }

            DB::commit();
            $this->info("Berhasil! Seluruh data server_app_state.json telah tersimpan ke dalam tabel database.");
            return 0;
        } catch (\Throwable $th) {
            DB::rollBack();
            $this->error("Gagal melakukan migrasi data: " . $th->getMessage());
            return 1;
        }
    }
}
