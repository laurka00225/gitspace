<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Roles;

/**
 * Actions autorisées sur un ticket pour un utilisateur (matrice des droits §2.2).
 * Le même calcul sert à l'API (contrôle côté serveur, ENF-02) et à l'interface (affichage des boutons).
 */
class TicketAbilities
{
    public static function for(User $u, Ticket $t): array
    {
        $a = [];
        $open = $t->isOpen();
        $s = $t->status;
        $security = $t->isSecurity();
        $isRequester = in_array($u->id, [$t->requester_id, $t->beneficiary_id], true);
        $isAssignee = $t->assignee_id === $u->id;
        $inGroup = $t->group_id && in_array($t->group_id, $u->groupIds(), true);
        $manager = $u->hasRole(Roles::RESPONSABLE);
        $rssi = $u->hasRole(Roles::RSSI);
        $n1 = $u->hasRole(Roles::N1);
        $n2 = $u->hasRole(Roles::N2, Roles::ASTREINTE);
        $n3 = $u->hasRole(Roles::N3);

        // Qui « traite » ce ticket ? (N3 : seulement les tickets qui lui sont transférés)
        $worker = $manager || ($rssi && $security) || $n1 || $n2 || ($n3 && ($isAssignee || $inGroup));
        // Qualifier / prioriser : N1, N2, Responsable ; RSSI pour la sécurité
        $qualifier = $n1 || $n2 || $manager || ($rssi && $security);

        if ($worker && $open) {
            if ($qualifier && $s !== Ticket::ATTENTE_VALIDATION) {
                $a[] = 'qualify';
            }
            if ($qualifier && $t->type === 'incident') {
                $a[] = 'prioritize';
            }
            if ($s !== Ticket::ATTENTE_VALIDATION && ($n1 || $n2 || $manager || ($rssi && $security))) {
                $a[] = 'assign';
            }
            if ($t->type && $s === Ticket::QUALIFIE) {
                $a[] = 'take_charge';
            }
            if ($s === Ticket::PRIS_EN_CHARGE) {
                $a[] = 'start';
            }
            if ($t->type && ! in_array($s, [Ticket::ATTENTE_VALIDATION, Ticket::NOUVEAU], true)) {
                $a[] = 'escalate';
                $a[] = 'supplier';
            }
            if (in_array($s, [Ticket::PRIS_EN_CHARGE, Ticket::EN_COURS, Ticket::CONTOURNE], true)) {
                $a[] = 'suspend';
                $a[] = 'resolve';
                if ($t->type === 'incident' && $s !== Ticket::CONTOURNE) {
                    $a[] = 'workaround';
                }
            }
            if ($t->isSuspended()) {
                $a[] = 'resume';
            }
            if (in_array($s, [Ticket::NOUVEAU, Ticket::QUALIFIE], true) && ($n1 || $manager)) {
                $a[] = 'redirect';
            }
            if ($s !== Ticket::RESOLU && ($n1 || $manager)) {
                $a[] = 'cancel';
            }
            if ($s === Ticket::ATTENTE_VALIDATION && ($n1 || $manager)) {
                $a[] = 'change_approver';
            }
            $a[] = 'note';
            $a[] = 'reply';
            $a[] = 'link';
            $a[] = 'downtime';
            $a[] = 'tags';
            if ($n1 || $n2 || $manager) {
                $a[] = 'merge';
            }
        }

        if ($worker && $open) {
            $a[] = 'add_watcher';
        }

        // Abonnement (suivre le ticket) pour les agents qui y ont accès
        if ($u->isAgent() && $open) {
            $a[] = 'follow';
        }

        if ($worker && $s === Ticket::RESOLU) {
            $a[] = 'close';
            $a[] = 'note';
        }

        // Demandeur
        if ($isRequester) {
            if ($s === Ticket::RESOLU) {
                $a[] = 'accept';
                $a[] = 'refuse_resolution';
            }
            if ($open) {
                $a[] = 'comment';
                $a[] = 'add_watcher';
            }
            if ($s === Ticket::NOUVEAU) {
                $a[] = 'cancel';
            }
        }

        // Réouverture sous 5 jours (EF-72)
        if ($s === Ticket::CLOS && ($isRequester || $worker || ($n1 || $n2 || $manager))
            && $t->closed_at && $t->closed_at->gte(now()->subDays(Setting::int('reopen_window_days')))) {
            $a[] = 'reopen';
        }

        // Validation préalable (EF-51)
        if ($s === Ticket::ATTENTE_VALIDATION) {
            $pending = $t->approvals->firstWhere('decision', 'en_attente');
            if ($pending && ($pending->approver_id === $u->id || $pending->approver?->delegate_id === $u->id)) {
                $a[] = 'approve';
            }
        }

        // Incidents de sécurité (EF-91)
        if ($security && $rssi && $open) {
            $a[] = 'security';
        }

        // Base de connaissances depuis le ticket (EF-74)
        if (($n1 || $n2 || $n3 || $manager) && in_array($s, [Ticket::RESOLU, Ticket::CLOS], true)) {
            $a[] = 'create_article';
        }

        // Abaisser un P1 : seul le Responsable Système (RG-04)
        if ($t->priority === 'P1' && $manager) {
            $a[] = 'lower_p1';
        }

        return array_values(array_unique($a));
    }

    public static function check(User $u, Ticket $t, string $action): void
    {
        abort_unless(in_array($action, self::for($u, $t), true), 403, 'Action non autorisée pour votre profil ou dans l\'état actuel du ticket.');
    }
}
