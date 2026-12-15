<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** An undone change leaves the active history but stays as an audit record. */
    public function up(): void
    {
        Schema::table('changes', function (Blueprint $table): void {
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('changes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('undone_by');
            $table->dropColumn('undone_at');
        });
    }
};
