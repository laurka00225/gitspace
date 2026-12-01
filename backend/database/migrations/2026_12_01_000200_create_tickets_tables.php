<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('problems', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->text('root_cause')->nullable();
            $table->text('workaround')->nullable();
            $table->text('corrective_actions')->nullable();
            $table->enum('status', ['ouvert', 'analyse', 'cause_identifiee', 'resolu', 'clos'])->default('ouvert');
            $table->string('origin')->nullable()->comment('p1, p2_repetes, manuel');
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('it_service_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->enum('type', ['incident', 'demande'])->nullable()->comment('null tant que non qualifié');
            $table->enum('channel', ['portail', 'courriel', 'telephone', 'visite', 'courrier', 'supervision'])->default('portail');
            $table->string('status', 30)->default('nouveau')->index();
            $table->foreignId('requester_id')->constrained('users');
            $table->foreignId('beneficiary_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('catalog_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('it_service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('description');
            $table->text('symptoms')->nullable();
            $table->string('workstation')->nullable();
            $table->text('error_message')->nullable();
            $table->json('form_data')->nullable()->comment('Champs spécifiques du catalogue');

            // Priorisation (§3)
            $table->char('impact', 1)->nullable();
            $table->unsignedTinyInteger('gravity')->nullable();
            $table->char('priority', 2)->nullable()->index();
            $table->boolean('security_spread')->default(false)->comment('Propagation / exfiltration');
            $table->boolean('isolation_decided')->default(false);
            $table->text('isolation_note')->nullable();

            // Affectation (§7)
            $table->foreignId('group_id')->nullable()->constrained('support_groups')->nullOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('level', ['N1', 'N2', 'N3'])->default('N1');
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('supplier_reference')->nullable();
            $table->foreignId('rssi_pilot_id')->nullable()->constrained('users')->nullOnDelete();

            // Dates clés
            $table->dateTime('registered_at')->comment('Horodatage d\'enregistrement (heure réelle de saisine)');
            $table->dateTime('qualified_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('workaround_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->dateTime('reopened_at')->nullable();

            // Échéances calculées (EF-31)
            $table->dateTime('qualification_due_at')->nullable();
            $table->dateTime('ack_due_at')->nullable();
            $table->dateTime('workaround_due_at')->nullable();
            $table->dateTime('resolution_due_at')->nullable();
            $table->dateTime('next_update_due_at')->nullable();
            $table->string('sla_calendar', 10)->default('business');
            $table->unsignedInteger('sla_ack_minutes')->nullable();
            $table->unsignedInteger('sla_workaround_minutes')->nullable();
            $table->unsignedInteger('sla_resolution_minutes')->nullable();
            $table->unsignedInteger('sla_update_minutes')->nullable();

            // Suspensions et mesures (EF-32, EF-38)
            $table->unsignedInteger('suspended_minutes')->default(0)->comment('Minutes de délai suspendues (selon le calendrier du ticket)');
            $table->dateTime('suspended_since')->nullable();
            $table->unsignedTinyInteger('requester_reminders')->default(0);
            $table->dateTime('last_reminder_at')->nullable();
            $table->unsignedInteger('effective_minutes')->nullable();
            $table->unsignedInteger('resolution_minutes_actual')->nullable();
            $table->unsignedInteger('downtime_minutes')->nullable()->comment('Indisponibilité d\'un service critique');
            $table->boolean('ack_met')->nullable();
            $table->boolean('workaround_met')->nullable();
            $table->boolean('resolution_met')->nullable();

            // Résolution (EF-66, EF-70)
            $table->text('workaround')->nullable();
            $table->text('cause')->nullable();
            $table->text('solution')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('resolved_level', ['N1', 'N2', 'N3'])->nullable();
            $table->string('closure_reason')->nullable();
            $table->unsignedTinyInteger('reopen_count')->default(0);
            $table->boolean('reopened_within_5_days')->default(false);

            // Réorientation / annulation (EF-12)
            $table->string('redirected_to')->nullable();
            $table->text('redirect_reason')->nullable();
            $table->text('cancel_reason')->nullable();

            // Escalades déjà déclenchées (drapeaux)
            $table->json('escalation_flags')->nullable();

            $table->foreignId('parent_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->foreignId('problem_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['type', 'status']);
            $table->index('registered_at');
        });

        Schema::create('ticket_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 40)->comment('creation, statut, champ, note, reponse, escalade, notification, validation...');
            $table->string('field')->nullable();
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->text('body')->nullable();
            $table->boolean('is_public')->default(false);
            $table->unsignedInteger('time_spent')->nullable()->comment('Minutes');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['ticket_id', 'created_at']);
        });

        Schema::create('suspensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['demandeur', 'fournisseur']);
            $table->string('reason');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->unsignedInteger('minutes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('approver_id')->constrained('users');
            $table->string('approver_type');
            $table->dateTime('requested_at');
            $table->enum('decision', ['en_attente', 'approuve', 'refuse'])->default('en_attente');
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->unsignedTinyInteger('reminders')->default(0);
            $table->dateTime('last_reminder_at')->nullable();
        });

        Schema::create('escalations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['fonctionnelle', 'hierarchique']);
            $table->string('from')->nullable();
            $table->string('to');
            $table->string('trigger')->comment('p1, seuil_75, competence, delai_depasse, 30_min, 2_h, 1_h, manuel');
            $table->text('diagnosis')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->morphs('attachable');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('incident_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('problem_id')->nullable()->constrained()->nullOnDelete();
            $table->string('origin')->default('p1');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('due_at');
            $table->text('chronology')->nullable();
            $table->text('impact')->nullable();
            $table->text('cause')->nullable();
            $table->text('actions')->nullable();
            $table->text('lessons')->nullable();
            $table->enum('status', ['a_rediger', 'soumis', 'valide'])->default('a_rediger');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('validated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('kb_articles', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->text('symptoms')->nullable();
            $table->text('cause')->nullable();
            $table->text('solution');
            $table->text('procedure')->nullable();
            $table->string('keywords')->nullable();
            $table->enum('visibility', ['interne', 'publique'])->default('interne');
            $table->enum('status', ['brouillon', 'publie', 'archive'])->default('brouillon');
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('published_at')->nullable();
            $table->date('reviewed_at')->nullable();
            $table->unsignedInteger('views')->default(0);
            $table->foreignId('source_ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('kb_article_ticket', function (Blueprint $table) {
            $table->foreignId('kb_article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->primary(['kb_article_id', 'ticket_id']);
        });

        Schema::create('surveys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('comment')->nullable();
            $table->dateTime('sent_at');
            $table->dateTime('answered_at')->nullable();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // Trace des courriels / SMS émis (EF-110, traçabilité des points d'avancement)
        Schema::create('outgoing_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 10)->default('mail');
            $table->string('template')->nullable();
            $table->string('recipient');
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->string('status', 20)->default('envoye');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('ticket_sequences', function (Blueprint $table) {
            $table->string('prefix')->primary();
            $table->unsignedInteger('last');
        });
    }

    public function down(): void
    {
        foreach (['ticket_sequences', 'outgoing_messages', 'notifications', 'surveys', 'kb_article_ticket', 'kb_articles',
            'incident_reports', 'attachments', 'escalations', 'approvals', 'suspensions', 'ticket_events', 'tickets', 'problems'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
