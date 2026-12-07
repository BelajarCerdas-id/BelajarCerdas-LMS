<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_feature_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_partner_id')->constrained('school_partners')->cascadeOnDelete();
            $table->string('feature_key', 64);
            $table->boolean('enabled')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('user_accounts')->nullOnDelete();
            $table->timestamps();
            $table->unique(['school_partner_id', 'feature_key']);
            $table->index('feature_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_feature_access');
    }
};
