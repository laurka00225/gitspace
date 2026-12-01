<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Version 2 : fonctionnalités courantes des outils de helpdesk du marché
 * (étiquettes, réponses types, abonnés, appareils mobiles pour les notifications).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('color', 20)->default('slate');
            $table->timestamps();
        });

        Schema::create('tag_ticket', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->primary(['tag_id', 'ticket_id']);
        });

        // Réponses types (macros) des agents
        Schema::create('canned_responses', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('shared')->default(true)->comment('Partagée avec tous les agents');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamps();
        });

        // Abonnés d'un ticket (agents qui suivent, collègues du demandeur en copie)
        Schema::create('ticket_watchers', function (Blueprint $table) {
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['ticket_id', 'user_id']);
        });

        // Appareils mobiles (notifications push)
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20)->default('android');
            $table->string('push_token', 512)->nullable();
            $table->string('name')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'push_token']);
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('merged_into_id')->nullable()->after('parent_id')->constrained('tickets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', fn (Blueprint $t) => $t->dropConstrainedForeignId('merged_into_id'));
        foreach (['devices', 'ticket_watchers', 'canned_responses', 'tag_ticket', 'tags'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
