<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Groupes de support (files d'attente) — EF-60
        Schema::create('support_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('level', ['N1', 'N2', 'N3']);
            $table->string('email')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('support_group_user', function (Blueprint $table) {
            $table->foreignId('support_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['support_group_id', 'user_id']);
        });

        // Catégories d'incident / de saisine — EF-11
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('is_security')->default(false);
            $table->foreignId('default_group_id')->nullable()->constrained('support_groups')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        // Services informatiques (dont services critiques) — EF-131, EF-123
        Schema::create('it_services', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('critical')->default(false);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('contact')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('contract')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // Motifs de suspension, de clôture, d'annulation, services de réorientation — EF-131
        Schema::create('reasons', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['suspension', 'closure', 'cancellation', 'redirection']);
            $table->string('label');
            $table->string('email')->nullable()->comment('Pour une réorientation : adresse du service cible');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // Catalogue des demandes de service — EF-40 à EF-43, annexe C
        Schema::create('catalog_items', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('examples')->nullable();
            $table->text('description')->nullable();
            $table->json('form_fields')->nullable()->comment('Champs spécifiques du formulaire');
            $table->unsignedInteger('ack_minutes')->comment('Délai de prise en compte (minutes ouvrées)');
            $table->unsignedInteger('realization_minutes')->nullable()->comment('Délai de réalisation (minutes ouvrées), null = selon planning');
            $table->enum('approval', ['none', 'manager', 'resource_owner', 'hierarchy', 'system_manager', 'change_committee', 'if_off_catalog'])->default('none');
            $table->boolean('identity_check')->default(false);
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('default_group_id')->nullable()->constrained('support_groups')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        // Catalogue des logiciels autorisés — EF-44
        Schema::create('software', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('version')->nullable();
            $table->string('publisher')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // Matrice de priorité — EF-20, EF-25, annexe A
        Schema::create('priority_matrix', function (Blueprint $table) {
            $table->id();
            $table->char('impact', 1);
            $table->unsignedTinyInteger('gravity');
            $table->char('priority', 2);
            $table->unique(['impact', 'gravity']);
        });

        // Délais par priorité — EF-39, annexe B (minutes ouvrées, ou calendaires si 24x7)
        Schema::create('sla_policies', function (Blueprint $table) {
            $table->id();
            $table->char('priority', 2);
            $table->unsignedInteger('ack_minutes');
            $table->unsignedInteger('workaround_minutes')->nullable();
            $table->unsignedInteger('resolution_minutes');
            $table->unsignedInteger('update_minutes')->nullable()->comment('Intervalle des points d\'avancement ; null = à la résolution');
            $table->enum('calendar', ['business', '24x7'])->default('business');
            $table->date('effective_from');
            $table->timestamps();
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('label');
        });

        // Paramètres clé/valeur (calendrier, seuils, délais de clôture...) — EF-132
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->string('label')->nullable();
            $table->string('type')->default('string');
            $table->timestamps();
        });

        // Modèles de messages — EF-111
        Schema::create('message_templates', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('label');
            $table->string('subject');
            $table->text('body');
            $table->timestamps();
        });

        // Planning d'astreinte — EF-95
        Schema::create('on_call_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('phone');
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['starts_at', 'ends_at']);
        });

        // Bandeau d'information (incident majeur en cours) — EF-114
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('message');
            $table->enum('level', ['info', 'warning', 'critical'])->default('warning');
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Journal d'audit non modifiable — ENF-04, EF-133
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'announcements', 'on_call_shifts', 'message_templates', 'settings', 'holidays', 'sla_policies',
            'priority_matrix', 'software', 'catalog_items', 'reasons', 'suppliers', 'it_services', 'categories',
            'support_group_user', 'support_groups'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
