<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 025: who entered an adjustment line, and one more row per role on the Feature
 * Permissions page, so HR can add lines without opening the payroll itself (nav_payroll).
 *
 * created_by has no foreign key: a line of an account that was deleted is still paid, and must
 * not look like an old line. MySQL cannot roll back DDL, so each step checks what is there.
 */
return new class extends Migration
{
    private const KEY = 'payroll_adjustments';

    public function up(): void
    {
        // The column first: with the rows HR gets the page, which needs it.
        if (!Schema::hasColumn('payroll_adjustments', 'created_by')) {
            $this->limitLockWait();
            Schema::table('payroll_adjustments', fn (Blueprint $table) => $table->unsignedBigInteger('created_by')->nullable());
        }

        foreach (['ceo', 'admin', 'hr_staff'] as $role) {
            // A row that is there already keeps what the CEO set.
            if (DB::table('feature_permissions')->where('feature_key', self::KEY)->where('role', $role)->exists()) {
                continue;
            }
            DB::table('feature_permissions')->insert([
                'feature_key'   => self::KEY,
                'feature_label' => 'Payroll: add additions and deductions (does not show pay)',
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

    /** The lines and their amounts stay; who entered them is lost. */
    public function down(): void
    {
        DB::table('feature_permissions')->where('feature_key', self::KEY)->delete();

        if (Schema::hasColumn('payroll_adjustments', 'created_by')) {
            $this->limitLockWait();
            // SQLite (the test database) needs its native drop switched on; the switch is global.
            $sqlite = DB::getDriverName() === 'sqlite';
            if ($sqlite) {
                Schema::useNativeSchemaOperationsIfPossible();
            }
            try {
                Schema::table('payroll_adjustments', fn (Blueprint $table) => $table->dropColumn('created_by'));
            } finally {
                if ($sqlite) {
                    Schema::useNativeSchemaOperationsIfPossible(false);
                }
            }
        }
    }

    /** After 10 seconds this stops instead of holding up the payroll pages: run it again. */
    private function limitLockWait(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 10');
        }
    }
};
