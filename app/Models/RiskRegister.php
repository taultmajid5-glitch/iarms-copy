<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RiskRegister extends Model
{
    protected $table = 'risk_registers';

    protected $fillable = [
        'risk_number',
        'code',
        'site',
        'department',
        'company_objective',
        'kpi_objective',
        'business_process',
        'activity',
        'risk_description',
        'top10_risk',
        'executive_category',
        'loss_event',
        'inherent_notes',
        'inherent_worst_case',
        'inherent_fin_impact',
        'inherent_impact',
        'inherent_likelihood',
        'inherent_risk_level',
        'control_description',
        'control_status',
        'control_effectiveness',
        'residual_notes',
        'residual_worst_case',
        'residual_fin_impact',
        'residual_impact',
        'residual_likelihood',
        'residual_risk_level',
        'treatment_plan',
        'pic',
        'due_date',
        'expected_impact',
        'expected_likelihood',
        'expected_risk_level',
        'raw_data',
    ];

    protected $casts = [
        'raw_data' => 'array',
    ];

    public function toFrontendArray(): array
    {
        return array_merge([
            'id' => (string) $this->id,
            'riskNumber' => $this->risk_number,
            'code' => $this->code ?? $this->risk_number,
            'site' => $this->site ?? '',
            'department' => $this->department ?? '',
            'companyObjective' => $this->company_objective ?? '',
            'kpiObjective' => $this->kpi_objective ?? '',
            'businessProcess' => $this->business_process ?? '',
            'activity' => $this->activity ?? '',
            'riskDescription' => $this->risk_description ?? '',
            'top10Risk' => $this->top10_risk ?? '',
            'executiveCategory' => $this->executive_category ?? '',
            'lossEvent' => $this->loss_event ?? '',
            'inherentNotes' => $this->inherent_notes ?? '',
            'inherentWorstCase' => $this->inherent_worst_case ?? '',
            'inherentFinImpact' => $this->inherent_fin_impact ?? '',
            'inherentImpact' => $this->inherent_impact ?? '',
            'inherentLikelihood' => $this->inherent_likelihood ?? '',
            'inherentRiskLevel' => $this->inherent_risk_level ?? 'Medium',
            'controlDescription' => $this->control_description ?? '',
            'controlStatus' => $this->control_status ?? '',
            'controlEffectiveness' => $this->control_effectiveness ?? '',
            'residualNotes' => $this->residual_notes ?? '',
            'residualWorstCase' => $this->residual_worst_case ?? '',
            'residualFinImpact' => $this->residual_fin_impact ?? '',
            'residualImpact' => $this->residual_impact ?? '',
            'residualLikelihood' => $this->residual_likelihood ?? '',
            'residualRiskLevel' => $this->residual_risk_level ?? 'Low',
            'treatmentPlan' => $this->treatment_plan ?? '',
            'pic' => $this->pic ?? '',
            'dueDate' => $this->due_date ?? '',
            'expectedImpact' => $this->expected_impact ?? '',
            'expectedLikelihood' => $this->expected_likelihood ?? '',
            'expectedRiskLevel' => $this->expected_risk_level ?? '',
        ], $this->raw_data ?? []);
    }
}
