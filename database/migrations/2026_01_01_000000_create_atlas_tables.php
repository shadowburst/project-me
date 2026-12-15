<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->string('name');
            $table->string('key')->unique();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('last_project_id')->nullable()->constrained('projects')->nullOnDelete();
        });
        Schema::create('project_user', function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'user_id']);
        });
        Schema::create('items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->unique(['project_id', 'number']);
            $table->foreignId('parent_id')->nullable()->constrained('items');
            $table->string('kind');
            $table->string('title');
            $table->text('description')->default('');
            $table->string('status')->default('planned');
            $table->jsonb('related_ids')->default('[]');
            $table->jsonb('links')->default('[]');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
        Schema::create('decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained();
            $table->text('text');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });
        Schema::create('questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained();
            $table->text('text');
            $table->jsonb('proposal')->nullable();
            $table->foreignId('decision_id')->nullable()->constrained();
            $table->unsignedBigInteger('exchange_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->text('message');
            $table->text('reply');
            $table->unsignedBigInteger('exchange_id')->nullable();
            $table->jsonb('item_ids');
            $table->jsonb('changes');
            $table->boolean('undoable')->default(false);
            $table->jsonb('undo_data')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('last_project_id'));
        foreach (['changes', 'questions', 'decisions', 'items', 'project_user', 'projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
