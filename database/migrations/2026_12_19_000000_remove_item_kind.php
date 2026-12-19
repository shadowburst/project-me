<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', fn (Blueprint $table) => $table->dropColumn('kind'));

        // Undo compares each proposal with its saved copy. Remove the field from both.
        DB::statement("UPDATE questions SET proposal = proposal - 'kind' WHERE proposal->'kind' IS NOT NULL");
        DB::statement(<<<'SQL'
            UPDATE changes SET undo_data = jsonb_set(undo_data, '{records}', (
                SELECT jsonb_agg(record #- '{before,proposal,kind}' #- '{after,proposal,kind}' ORDER BY position)
                FROM jsonb_array_elements(undo_data->'records') WITH ORDINALITY AS entries(record, position)
            ))
            WHERE jsonb_path_exists(undo_data, '$.records[*].*.proposal.kind')
            SQL);
    }

    public function down(): void
    {
        Schema::table('items', fn (Blueprint $table) => $table->string('kind')->default('concept'));
    }
};
