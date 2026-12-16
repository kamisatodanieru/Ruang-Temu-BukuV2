<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('identity_hash', 64)->nullable()->unique()->after('email');
            $table->string('identity_masked', 40)->nullable()->after('identity_hash');
            $table->string('ktm_photo_path', 255)->nullable()->after('identity_masked');
            $table->timestamp('ktm_uploaded_at')->nullable()->after('ktm_photo_path');
            $table->unsignedTinyInteger('ktm_upload_attempts')->default(0)->after('ktm_uploaded_at');
            $table->timestamp('member_verified_at')->nullable()->index()->after('ktm_upload_attempts');
            $table->foreignId('member_verified_by')->nullable()->after('member_verified_at')->constrained('users')->nullOnDelete();
            $table->timestamp('verification_rejected_at')->nullable()->after('member_verified_by');
            $table->foreignId('verification_rejected_by')->nullable()->after('verification_rejected_at')->constrained('users')->nullOnDelete();
            $table->string('verification_rejection_reason', 500)->nullable()->after('verification_rejected_by');
        });

        // Akun aktif yang sudah ada sebelum fitur verifikasi KTM tetap dianggap terverifikasi.
        DB::table('users')
            ->where('status', 'active')
            ->whereNull('member_verified_at')
            ->update(['member_verified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('verification_rejected_by');
            $table->dropConstrainedForeignId('member_verified_by');
            $table->dropUnique(['identity_hash']);
            $table->dropIndex(['member_verified_at']);
            $table->dropColumn([
                'identity_hash',
                'identity_masked',
                'ktm_photo_path',
                'ktm_uploaded_at',
                'ktm_upload_attempts',
                'member_verified_at',
                'verification_rejected_at',
                'verification_rejection_reason',
            ]);
        });
    }
};
