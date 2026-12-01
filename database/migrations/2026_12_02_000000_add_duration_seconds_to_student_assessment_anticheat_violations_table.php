<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How long the student was away after losing focus (tab hidden / window blur).
     * Annotates the violation recorded at the moment of leaving.
     */
    public function up(): void
    {
        if (Schema::hasTable('student_assessment_anticheat_violations') && !Schema::hasColumn('student_assessment_anticheat_violations', 'duration_seconds')) {
            Schema::table('student_assessment_anticheat_violations', function (Blueprint $table) {
                $table->unsignedInteger('duration_seconds')->nullable()->after('reason');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('student_assessment_anticheat_violations', 'duration_seconds')) {
            Schema::table('student_assessment_anticheat_violations', function (Blueprint $table) {
                $table->dropColumn('duration_seconds');
            });
        }
    }
};
