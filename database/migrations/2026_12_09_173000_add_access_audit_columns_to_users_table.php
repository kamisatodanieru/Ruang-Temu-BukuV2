<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_login_at')->nullable()->index()->after('remember_token');
            $table->timestamp('last_reviewed_at')->nullable()->index()->after('last_login_at');
            $table->foreignId('last_reviewed_by')->nullable()->after('last_reviewed_at')->constrained('users')->nullOnDelete();
            $table->string('last_review_decision', 30)->nullable()->after('last_reviewed_by');
            $table->string('last_review_note', 255)->nullable()->after('last_review_decision');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['last_reviewed_by']);
            $table->dropColumn([
                'last_login_at',
                'last_reviewed_at',
                'last_reviewed_by',
                'last_review_decision',
                'last_review_note',
            ]);
        });
    }
};
