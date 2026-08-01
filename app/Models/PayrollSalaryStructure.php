<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollSalaryStructure extends Model
{
    protected $fillable = ['name', 'reference', 'salary_rules_count'];

    public function structureRules(): HasMany
    {
        return $this->hasMany(PayrollSalaryStructureRule::class, 'payroll_salary_structure_id')
            ->with('rule')
            ->orderBy('sequence');
    }

    public function refreshRulesCount(): void
    {
        $this->forceFill([
            'salary_rules_count' => $this->structureRules()->where('active', true)->count(),
        ])->save();
    }
}
