<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    public const NOUVEAU = 'nouveau';
    public const QUALIFIE = 'qualifie';
    public const ATTENTE_VALIDATION = 'attente_validation';
    public const PRIS_EN_CHARGE = 'pris_en_charge';
    public const EN_COURS = 'en_cours';
    public const ATTENTE_DEMANDEUR = 'attente_demandeur';
    public const ATTENTE_FOURNISSEUR = 'attente_fournisseur';
    public const CONTOURNE = 'contourne';
    public const RESOLU = 'resolu';
    public const CLOS = 'clos';
    public const REFUSE = 'refuse';
    public const REORIENTE = 'reoriente';
    public const ANNULE = 'annule';

    public const STATUS_LABELS = [
        self::NOUVEAU => 'Nouveau',
        self::QUALIFIE => 'Qualifié',
        self::ATTENTE_VALIDATION => 'En attente de validation',
        self::PRIS_EN_CHARGE => 'Pris en charge',
        self::EN_COURS => 'En cours',
        self::ATTENTE_DEMANDEUR => 'En attente demandeur',
        self::ATTENTE_FOURNISSEUR => 'En attente fournisseur',
        self::CONTOURNE => 'Contourné',
        self::RESOLU => 'Résolu',
        self::CLOS => 'Clos',
        self::REFUSE => 'Refusé',
        self::REORIENTE => 'Réorienté',
        self::ANNULE => 'Annulé',
    ];

    /** Statuts « terminés » : plus aucun délai ne court. */
    public const FINAL = [self::CLOS, self::REFUSE, self::REORIENTE, self::ANNULE];

    /** Statuts où la résolution est acquise ou le ticket terminé. */
    public const DONE = [self::RESOLU, self::CLOS, self::REFUSE, self::REORIENTE, self::ANNULE];

    public const SUSPENDED = [self::ATTENTE_DEMANDEUR, self::ATTENTE_FOURNISSEUR];

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => self::NOUVEAU,
        'level' => 'N1',
        'sla_calendar' => 'business',
        'security_spread' => false,
        'isolation_decided' => false,
        'suspended_minutes' => 0,
        'requester_reminders' => 0,
        'reopen_count' => 0,
        'reopened_within_5_days' => false,
    ];

    protected function casts(): array
    {
        $dates = ['registered_at', 'qualified_at', 'approved_at', 'acknowledged_at', 'workaround_at', 'resolved_at', 'closed_at',
            'reopened_at', 'qualification_due_at', 'ack_due_at', 'workaround_due_at', 'resolution_due_at', 'next_update_due_at',
            'suspended_since', 'last_reminder_at'];

        return array_fill_keys($dates, 'datetime') + [
            'form_data' => 'array',
            'escalation_flags' => 'array',
            'security_spread' => 'boolean',
            'isolation_decided' => 'boolean',
            'ack_met' => 'boolean',
            'workaround_met' => 'boolean',
            'resolution_met' => 'boolean',
            'reopened_within_5_days' => 'boolean',
        ];
    }

    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requester_id'); }
    public function beneficiary(): BelongsTo { return $this->belongsTo(User::class, 'beneficiary_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function assignee(): BelongsTo { return $this->belongsTo(User::class, 'assignee_id'); }
    public function group(): BelongsTo { return $this->belongsTo(SupportGroup::class, 'group_id'); }
    public function category(): BelongsTo { return $this->belongsTo(Category::class); }
    public function catalogItem(): BelongsTo { return $this->belongsTo(CatalogItem::class); }
    public function itService(): BelongsTo { return $this->belongsTo(ItService::class); }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function parent(): BelongsTo { return $this->belongsTo(Ticket::class, 'parent_id'); }
    public function problem(): BelongsTo { return $this->belongsTo(Problem::class); }
    public function rssiPilot(): BelongsTo { return $this->belongsTo(User::class, 'rssi_pilot_id'); }
    public function resolver(): BelongsTo { return $this->belongsTo(User::class, 'resolved_by'); }
    public function children(): HasMany { return $this->hasMany(Ticket::class, 'parent_id'); }
    public function events(): HasMany { return $this->hasMany(TicketEvent::class)->orderBy('created_at')->orderBy('id'); }
    public function suspensions(): HasMany { return $this->hasMany(Suspension::class)->orderBy('started_at'); }
    public function approvals(): HasMany { return $this->hasMany(Approval::class)->orderBy('requested_at'); }
    public function escalations(): HasMany { return $this->hasMany(Escalation::class)->orderBy('created_at'); }
    public function reports(): HasMany { return $this->hasMany(IncidentReport::class); }
    public function survey() { return $this->hasOne(Survey::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
    public function articles() { return $this->belongsToMany(KbArticle::class); }
    public function tags() { return $this->belongsToMany(Tag::class); }
    public function watchers() { return $this->belongsToMany(User::class, 'ticket_watchers')->withPivot('created_at'); }
    public function mergedInto(): BelongsTo { return $this->belongsTo(Ticket::class, 'merged_into_id'); }

    public function isSecurity(): bool
    {
        return (bool) $this->category?->is_security;
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, self::DONE, true);
    }

    public function isSuspended(): bool
    {
        return in_array($this->status, self::SUSPENDED, true);
    }

    public function flag(string $key): bool
    {
        return (bool) ($this->escalation_flags[$key] ?? false);
    }

    public function setFlag(string $key): void
    {
        $flags = $this->escalation_flags ?? [];
        $flags[$key] = now()->toIso8601String();
        $this->escalation_flags = $flags;
    }

    /**
     * Tickets visibles par l'utilisateur (matrice des droits §2.2, EF-92, ENF-02).
     */
    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        $securityCategoryIds = Category::query()->where('is_security', true)->pluck('id')->all();

        // Responsable Système et RSSI : tout
        if ($user->hasRole(Roles::RESPONSABLE, Roles::RSSI)) {
            return $q;
        }

        $groupIds = $user->groupIds();

        return $q->where(function (Builder $w) use ($user, $groupIds, $securityCategoryIds) {
            // Ses propres tickets (demandeur / bénéficiaire)
            $w->where('requester_id', $user->id)
                ->orWhere('beneficiary_id', $user->id)
                ->orWhere('assignee_id', $user->id)
                // Abonnés (collègues en copie, agents qui suivent)
                ->orWhereHas('watchers', fn ($a) => $a->where('users.id', $user->id))
                // Tickets dont il est valideur
                ->orWhereHas('approvals', fn ($a) => $a->where('approver_id', $user->id))
                ->orWhereHas('approvals', fn ($a) => $a->whereIn('approver_id', User::query()->where('delegate_id', $user->id)->select('id')));

            $nonSecurity = function (Builder $s) use ($securityCategoryIds) {
                $s->whereNull('category_id')->orWhereNotIn('category_id', $securityCategoryIds ?: [0]);
            };

            if ($user->hasRole(Roles::N1, Roles::ADMIN)) {
                // N1 et administrateur : tous les tickets, sauf sécurité (sauf groupe affecté)
                $w->orWhere($nonSecurity);
            } elseif ($user->hasRole(Roles::N2, Roles::ASTREINTE)) {
                // N2 : tickets de ses groupes, et non affectés à un groupe
                $w->orWhere(fn ($g) => $g->where($nonSecurity)->where(fn ($x) => $x->whereIn('group_id', $groupIds ?: [0])->orWhereNull('group_id')));
            }

            if ($groupIds && $user->isAgent()) {
                // Intervenants du groupe affecté (y compris N3 et tickets de sécurité)
                $w->orWhereIn('group_id', $groupIds);
            }
        });
    }

    public function isVisibleTo(User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->id)->exists();
    }
}
