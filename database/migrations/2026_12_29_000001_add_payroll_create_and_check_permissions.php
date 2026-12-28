<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 023: two more rows per role on the Feature Permissions page, so HR can create a payroll
 * run and check the payroll Excel against it without opening the payroll itself (nav_payroll).
 * Rows only, in the table that already holds the other permissions.
 */
return new class extends Migration
{
    private const FEATURES = [
        'payroll_create'      => 'Payroll: create a run (does not show pay)',
        'payroll_excel_check' => 'Payroll: check with Excel (does not show pay)',
    ];

    public function up(): void
    {
        foreach (self::FEATURES as $key => $label) {
            foreach (['ceo', 'admin', 'hr_staff'] as $role) {
                // A row that is there already keeps what the CEO set.
                if (DB::table('feature_permissions')->where('feature_key', $key)->where('role', $role)->exists()) {
                    continue;
                }
                DB::table('feature_permissions')->insert([
                    'feature_key'   => $key,
                    'feature_label' => $label,
                    'category'      => 'navigation',
                    'role'          => $role,
                    'can_view'      => true,
                    'can_edit'      => true, // unused for navigation, as for the other rows
                    'sort_order'    => 105, // beside nav_payroll
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('feature_permissions')->whereIn('feature_key', array_keys(self::FEATURES))->delete();
    }
};
