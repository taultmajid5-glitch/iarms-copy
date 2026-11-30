<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\RiskRegister;
use Illuminate\Support\Facades\Http;

class RiskRegisterController extends Controller
{
    const RISK_SHEET_CSV = 'https://docs.google.com/spreadsheets/d/1JSugcnXqujmxcyDhlF1IwIefDdtPxkRC/export?format=csv';

    public function getRisks()
    {
        try {
            $items = RiskRegister::all()->map(fn($r) => $r->toFrontendArray())->values();
            $sheetRisks = $this->fetchLiveSheetData();

            return response()->json([
                'success' => true,
                'items' => $items,
                'sheetRisks' => $sheetRisks,
                'totalSheet' => count($sheetRisks),
                'timestamp' => now()->toISOString(),
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'error' => $th->getMessage(),
                'items' => [],
                'sheetRisks' => [],
            ], 500);
        }
    }

    public function getLiveSheet()
    {
        try {
            $sheetRisks = $this->fetchLiveSheetData();
            return response()->json([
                'success' => true,
                'count' => count($sheetRisks),
                'sheetRisks' => $sheetRisks,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'error' => $th->getMessage(),
                'sheetRisks' => [],
            ], 500);
        }
    }

    public function saveRisk(Request $request)
    {
        try {
            $raw = $request->all();
            $item = $raw['risk'] ?? $raw;
            $riskNumber = $item['riskNumber'] ?? $item['code'] ?? $item['id'] ?? $raw['riskNumber'] ?? $raw['code'] ?? $raw['id'] ?? null;

            if (!$riskNumber) {
                return response()->json(['success' => false, 'error' => 'Risk number is required'], 400);
            }

            $risk = RiskRegister::updateOrCreate(
                ['risk_number' => $riskNumber],
                [
                    'code' => $item['code'] ?? $riskNumber,
                    'site' => $item['site'] ?? '',
                    'department' => $item['department'] ?? '',
                    'company_objective' => $item['companyObjective'] ?? '',
                    'kpi_objective' => $item['kpiObjective'] ?? '',
                    'business_process' => $item['businessProcess'] ?? '',
                    'activity' => $item['activity'] ?? '',
                    'risk_description' => $item['riskDescription'] ?? '',
                    'top10_risk' => $item['top10Risk'] ?? '',
                    'executive_category' => $item['executiveCategory'] ?? '',
                    'loss_event' => $item['lossEvent'] ?? '',
                    'inherent_notes' => $item['inherentNotes'] ?? '',
                    'inherent_worst_case' => $item['inherentWorstCase'] ?? '',
                    'inherent_fin_impact' => $item['inherentFinImpact'] ?? '',
                    'inherent_impact' => $item['inherentImpact'] ?? '',
                    'inherent_likelihood' => $item['inherentLikelihood'] ?? '',
                    'inherent_risk_level' => $item['inherentRiskLevel'] ?? 'Medium',
                    'control_description' => $item['controlDescription'] ?? '',
                    'control_status' => $item['controlStatus'] ?? '',
                    'control_effectiveness' => $item['controlEffectiveness'] ?? '',
                    'residual_notes' => $item['residualNotes'] ?? '',
                    'residual_worst_case' => $item['residualWorstCase'] ?? '',
                    'residual_fin_impact' => $item['residualFinImpact'] ?? '',
                    'residual_impact' => $item['residualImpact'] ?? '',
                    'residual_likelihood' => $item['residualLikelihood'] ?? '',
                    'residual_risk_level' => $item['residualRiskLevel'] ?? 'Low',
                    'treatment_plan' => $item['treatmentPlan'] ?? '',
                    'pic' => $item['pic'] ?? '',
                    'due_date' => $item['dueDate'] ?? '',
                    'expected_impact' => $item['expectedImpact'] ?? '',
                    'expected_likelihood' => $item['expectedLikelihood'] ?? '',
                    'expected_risk_level' => $item['expectedRiskLevel'] ?? '',
                    'raw_data' => $item,
                ]
            );

            return response()->json([
                'success' => true,
                'item' => $risk->toFrontendArray(),
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    public function deleteRisk(string $riskNumber)
    {
        try {
            RiskRegister::where('risk_number', $riskNumber)->orWhere('code', $riskNumber)->delete();
            return response()->json(['success' => true, 'message' => "Risk {$riskNumber} berhasil dihapus"]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'error' => $th->getMessage()], 500);
        }
    }

    private function fetchLiveSheetData(): array
    {
        try {
            $response = Http::timeout(10)->get(self::RISK_SHEET_CSV);
            if ($response->successful()) {
                return $this->parseCsv($response->body());
            }
        } catch (\Throwable $e) {}
        return [];
    }

    private function parseCsv(string $csvContent): array
    {
        $lines = explode("\n", str_replace("\r", "", $csvContent));
        if (count($lines) < 4) return [];

        $items = [];
        for ($i = 3; $i < count($lines); $i++) {
            $row = str_getcsv($lines[$i]);
            if (count($row) < 5) continue;

            $no = trim($row[0] ?? '');
            $riskNum = trim($row[1] ?? '');
            $site = trim($row[2] ?? '');
            $dept = trim($row[3] ?? '');
            $riskDesc = trim($row[8] ?? '');

            if (!$no && !$riskNum && !$site && !$dept && !$riskDesc) continue;

            $items[] = [
                'no' => $no,
                'riskNumber' => $riskNum,
                'site' => $site,
                'department' => $dept,
                'companyObjective' => trim($row[4] ?? ''),
                'kpiObjective' => trim($row[5] ?? ''),
                'businessProcess' => trim($row[6] ?? ''),
                'activity' => trim($row[7] ?? ''),
                'riskDescription' => $riskDesc,
                'top10Risk' => trim($row[9] ?? ''),
                'executiveCategory' => trim($row[10] ?? ''),
                'lossEvent' => trim($row[11] ?? ''),
                'inherentNotes' => trim($row[12] ?? ''),
                'inherentWorstCase' => trim($row[13] ?? ''),
                'inherentFinImpact' => trim($row[18] ?? ''),
                'inherentImpact' => trim($row[23] ?? ''),
                'inherentLikelihood' => trim($row[24] ?? ''),
                'inherentRiskLevel' => trim($row[25] ?? '') ?: 'Medium',
                'controlDescription' => trim($row[26] ?? ''),
                'controlStatus' => trim($row[27] ?? ''),
                'controlEffectiveness' => trim($row[28] ?? ''),
                'residualNotes' => trim($row[29] ?? ''),
                'residualWorstCase' => trim($row[30] ?? ''),
                'residualFinImpact' => trim($row[35] ?? ''),
                'residualImpact' => trim($row[40] ?? ''),
                'residualLikelihood' => trim($row[41] ?? ''),
                'residualRiskLevel' => trim($row[42] ?? '') ?: 'Low',
                'treatmentPlan' => trim($row[43] ?? ''),
                'pic' => trim($row[44] ?? ''),
                'dueDate' => trim($row[45] ?? ''),
                'expectedImpact' => trim($row[46] ?? ''),
                'expectedLikelihood' => trim($row[47] ?? ''),
                'expectedRiskLevel' => trim($row[48] ?? ''),
            ];
        }
        return $items;
    }
}
