<?php

namespace Database\Seeders;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Holiday;
use App\Models\ItService;
use App\Models\MessageTemplate;
use App\Models\PriorityMatrix;
use App\Models\Reason;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SlaPolicy;
use App\Models\Software;
use App\Models\Supplier;
use App\Models\SupportGroup;
use App\Support\Roles;
use Illuminate\Database\Seeder;

/**
 * Paramétrage initial tiré de la Procédure (annexes A à D du cahier des charges).
 * Exécutable en production : php artisan db:seed --class=ReferenceSeeder
 */
class ReferenceSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Roles::LABELS as $code => $label) {
            Role::query()->updateOrCreate(['code' => $code], ['label' => $label]);
        }

        foreach (Setting::DEFAULTS as $k => $v) {
            Setting::query()->firstOrCreate(['key' => $k], ['value' => $v]);
        }
        Setting::flush();

        // Annexe A — matrice DSI
        $matrix = ['A' => ['P1', 'P1', 'P2', 'P3'], 'B' => ['P1', 'P2', 'P2', 'P3'], 'C' => ['P2', 'P2', 'P3', 'P4'], 'D' => ['P3', 'P3', 'P4', 'P4']];
        foreach ($matrix as $impact => $row) {
            foreach ($row as $i => $p) {
                PriorityMatrix::query()->updateOrCreate(['impact' => $impact, 'gravity' => $i + 1], ['priority' => $p]);
            }
        }

        // Annexe B — délais des incidents (minutes ; 1 jour ouvré = 600 min, P2 = 8 h ouvrées)
        $sla = [
            ['P1', 15, 120, 240, 60, '24x7'],
            ['P2', 30, 240, 480, 120, 'business'],
            ['P3', 120, 600, 1800, 600, 'business'],
            ['P4', 240, null, 3000, null, 'business'],
        ];
        foreach ($sla as [$p, $ack, $wa, $res, $upd, $cal]) {
            SlaPolicy::query()->updateOrCreate(['priority' => $p, 'effective_from' => '2026-01-01'],
                ['ack_minutes' => $ack, 'workaround_minutes' => $wa, 'resolution_minutes' => $res, 'update_minutes' => $upd, 'calendar' => $cal]);
        }

        // Groupes de support (EF-60)
        $groups = [];
        foreach ([['N1 — Support / helpdesk', 'N1'], ['N2 — Serveurs et virtualisation', 'N2'], ['N2 — Annuaire et messagerie', 'N2'],
            ['N2 — Sauvegarde et stockage', 'N2'], ['N2 — Postes et impression', 'N2'], ['N3 — Experts, éditeurs, prestataires', 'N3']] as [$name, $level]) {
            $groups[$name] = SupportGroup::query()->firstOrCreate(['name' => $name], ['level' => $level]);
        }
        $g = fn ($k) => $groups[$k]->id;

        // Catégories (EF-11)
        $cats = [
            ['serveur', 'Serveur', false, 'N2 — Serveurs et virtualisation'],
            ['annuaire', 'Annuaire / comptes', false, 'N2 — Annuaire et messagerie'],
            ['messagerie', 'Messagerie', false, 'N2 — Annuaire et messagerie'],
            ['poste', 'Poste de travail', false, 'N1 — Support / helpdesk'],
            ['impression', 'Impression', false, 'N1 — Support / helpdesk'],
            ['sauvegarde', 'Sauvegarde / restauration', false, 'N2 — Sauvegarde et stockage'],
            ['partage', 'Partages de fichiers', false, 'N2 — Serveurs et virtualisation'],
            ['securite', 'Sécurité (virus, intrusion, fuite)', true, 'N2 — Serveurs et virtualisation'],
            ['autre', 'Autre', false, 'N1 — Support / helpdesk'],
        ];
        $categoryIds = [];
        foreach ($cats as $i => [$code, $name, $sec, $group]) {
            $categoryIds[$code] = Category::query()->updateOrCreate(['code' => $code], ['name' => $name, 'is_security' => $sec, 'default_group_id' => $g($group), 'sort' => $i])->id;
        }

        // Services informatiques (dont critiques)
        foreach ([['Messagerie Exchange', 'messagerie', true], ['Active Directory', 'annuaire', true], ['Serveurs de fichiers', 'partage', true],
            ['Hyperviseurs VMware', 'serveur', true], ['Sauvegarde Veeam', 'sauvegarde', false], ['Impression centralisée', 'impression', false],
            ['Antivirus / EDR', 'securite', true]] as [$name, $cat, $crit]) {
            ItService::query()->firstOrCreate(['name' => $name], ['category_id' => $categoryIds[$cat], 'critical' => $crit]);
        }

        // Annexe C — catalogue des demandes
        $catalog = [
            ['information', 'Information / conseil', 'Question sur un outil, procédure', 120, 600, 'none', false, 'autre', 'N1 — Support / helpdesk', []],
            ['mot_de_passe', 'Réinitialisation de mot de passe / déblocage de compte', 'Compte verrouillé, mot de passe expiré', 30, 60, 'none', true, 'annuaire', 'N1 — Support / helpdesk', [
                ['name' => 'compte', 'label' => 'Compte concerné (identifiant)', 'type' => 'text', 'required' => true],
                ['name' => 'nature', 'label' => 'Nature', 'type' => 'select', 'options' => ['Réinitialisation du mot de passe', 'Déblocage du compte'], 'required' => true],
                ['name' => 'controle_identite', 'label' => 'Contrôle d\'identité effectué (méthode)', 'type' => 'select', 'agent_only' => true,
                    'options' => ['Présentation de la carte professionnelle', 'Rappel sur le numéro de l\'annuaire', 'Validation par le supérieur hiérarchique', 'Questions de vérification']],
            ]],
            ['compte', 'Création, modification, désactivation de compte', 'Arrivée, départ, changement de service', 240, 1200, 'manager', false, 'annuaire', 'N2 — Annuaire et messagerie', [
                ['name' => 'nature', 'label' => 'Nature', 'type' => 'select', 'options' => ['arrivee' => 'Arrivée (création)', 'modification' => 'Changement de service (modification)', 'depart' => 'Départ (désactivation)'], 'required' => true],
                ['name' => 'agent_nom', 'label' => 'Nom et prénoms de l\'agent', 'type' => 'text', 'required' => true],
                ['name' => 'agent_service', 'label' => 'Service d\'affectation', 'type' => 'text', 'required' => true],
                ['name' => 'date_arrivee', 'label' => 'Date d\'arrivée', 'type' => 'date', 'show_if' => ['nature' => 'arrivee']],
                ['name' => 'date_depart', 'label' => 'Date de départ (désactivation le jour même)', 'type' => 'date', 'show_if' => ['nature' => 'depart']],
                ['name' => 'profil', 'label' => 'Profil / groupes souhaités', 'type' => 'textarea'],
            ]],
            ['droits', 'Droits d\'accès', 'Partage, boîte fonctionnelle, groupe', 240, 1200, 'resource_owner', false, 'partage', 'N2 — Annuaire et messagerie', [
                ['name' => 'ressource', 'label' => 'Ressource (partage, boîte, groupe)', 'type' => 'text', 'required' => true],
                ['name' => 'proprietaire_id', 'label' => 'Propriétaire de la ressource', 'type' => 'user', 'required' => true],
                ['name' => 'type_acces', 'label' => 'Type d\'accès', 'type' => 'select', 'options' => ['Lecture', 'Lecture / écriture', 'Contrôle total'], 'required' => true],
            ]],
            ['restauration', 'Restauration de données', 'Fichier supprimé, version antérieure', 120, 600, 'none', false, 'sauvegarde', 'N2 — Sauvegarde et stockage', [
                ['name' => 'chemin', 'label' => 'Chemin du fichier ou du dossier', 'type' => 'text', 'required' => true],
                ['name' => 'date_version', 'label' => 'Date / version souhaitée', 'type' => 'date', 'required' => true],
            ]],
            ['installation', 'Installation ou mise à jour logicielle', 'Logiciel du catalogue, pilote, mise à jour', 240, 1800, 'if_off_catalog', false, 'poste', 'N2 — Postes et impression', [
                ['name' => 'logiciel', 'label' => 'Logiciel', 'type' => 'software', 'required' => true],
                ['name' => 'hors_catalogue', 'label' => 'Logiciel hors catalogue (validation hiérarchique requise)', 'type' => 'checkbox'],
                ['name' => 'poste', 'label' => 'Poste concerné', 'type' => 'text'],
            ]],
            ['materiel', 'Mise à disposition de matériel', 'Poste, imprimante, périphérique en stock', 600, 3000, 'hierarchy', false, 'poste', 'N2 — Postes et impression', [
                ['name' => 'materiel', 'label' => 'Matériel demandé', 'type' => 'text', 'required' => true],
                ['name' => 'justification', 'label' => 'Justification', 'type' => 'textarea'],
            ]],
            ['serveur_vm', 'Création de serveur, VM ou espace de stockage', 'Nouvel environnement applicatif', 600, 6000, 'system_manager', false, 'serveur', 'N2 — Serveurs et virtualisation', [
                ['name' => 'environnement', 'label' => 'Environnement / application', 'type' => 'text', 'required' => true],
                ['name' => 'ressources', 'label' => 'Ressources (vCPU, RAM, disque, OS)', 'type' => 'textarea', 'required' => true],
                ['name' => 'date_souhaitee', 'label' => 'Date souhaitée', 'type' => 'date'],
            ]],
            ['changement', 'Évolution ou changement planifié', 'Migration, modification de configuration', 600, null, 'change_committee', false, 'serveur', 'N2 — Serveurs et virtualisation', [
                ['name' => 'description_changement', 'label' => 'Description du changement', 'type' => 'textarea', 'required' => true],
                ['name' => 'date_planifiee', 'label' => 'Date planifiée', 'type' => 'date'],
                ['name' => 'retour_arriere', 'label' => 'Plan de retour arrière', 'type' => 'textarea'],
            ]],
        ];
        foreach ($catalog as $i => [$code, $name, $ex, $ack, $real, $appr, $idc, $cat, $group, $fields]) {
            CatalogItem::query()->updateOrCreate(['code' => $code], ['name' => $name, 'examples' => $ex, 'ack_minutes' => $ack, 'realization_minutes' => $real,
                'approval' => $appr, 'identity_check' => $idc, 'category_id' => $categoryIds[$cat], 'default_group_id' => $g($group), 'form_fields' => $fields, 'sort' => $i]);
        }

        foreach ([['Microsoft 365 Apps', '2024'], ['Adobe Acrobat Reader', 'DC'], ['7-Zip', '24'], ['Mozilla Firefox ESR', '128'], ['Google Chrome', 'Entreprise'],
            ['VLC', '3'], ['Notepad++', '8'], ['LibreOffice', '24']] as [$n, $v]) {
            Software::query()->firstOrCreate(['name' => $n], ['version' => $v]);
        }
        foreach (['Microsoft (support Premier)', 'VMware / Broadcom', 'Veeam', 'Prestataire infogérance'] as $s) {
            Supplier::query()->firstOrCreate(['name' => $s]);
        }

        $reasons = [
            ['suspension', 'Information complémentaire demandée'], ['suspension', 'Demandeur absent / injoignable'], ['suspension', 'Attente d\'une pièce du fournisseur'],
            ['suspension', 'Attente d\'intervention de l\'éditeur'], ['cancellation', 'Doublon'], ['cancellation', 'Saisine sans objet'],
            ['closure', 'Résolution acceptée'], ['closure', 'Sans réponse du demandeur'],
            ['redirection', 'Service Réseau'], ['redirection', 'Service Études et Développement'], ['redirection', 'Achats'],
        ];
        foreach ($reasons as [$type, $label]) {
            Reason::query()->firstOrCreate(['type' => $type, 'label' => $label]);
        }

        // Jours fériés (à vérifier chaque année, dates des fêtes religieuses à confirmer)
        foreach ([
            ['2026-01-01', 'Jour de l\'An'], ['2026-03-20', 'Aïd el-Fitr (à confirmer)'], ['2026-04-06', 'Lundi de Pâques'], ['2026-05-01', 'Fête du Travail'],
            ['2026-05-14', 'Ascension'], ['2026-05-25', 'Lundi de Pentecôte'], ['2026-05-27', 'Tabaski (à confirmer)'], ['2026-08-07', 'Fête de l\'Indépendance'],
            ['2026-08-15', 'Assomption'], ['2026-08-26', 'Maouloud (à confirmer)'], ['2026-11-01', 'Toussaint'], ['2026-11-15', 'Journée nationale de la Paix'], ['2026-12-25', 'Noël'],
            ['2027-01-01', 'Jour de l\'An'], ['2027-03-29', 'Lundi de Pâques'], ['2027-05-01', 'Fête du Travail'], ['2027-05-06', 'Ascension'],
            ['2027-05-17', 'Lundi de Pentecôte'], ['2027-08-07', 'Fête de l\'Indépendance'], ['2027-08-15', 'Assomption'], ['2027-11-01', 'Toussaint'],
            ['2027-11-15', 'Journée nationale de la Paix'], ['2027-12-25', 'Noël'],
        ] as [$d, $l]) {
            Holiday::query()->firstOrCreate(['date' => $d], ['label' => $l]);
        }

        $this->templates();
        $this->canned();
    }

    /** Réponses types partagées (v2). */
    private function canned(): void
    {
        foreach ([
            ['Accusé de prise en charge', "Bonjour {{demandeur}},

Je prends en charge votre ticket {{numero}}. Je reviens vers vous dès que possible.

Cordialement,
{{agent}}"],
            ["Demande de capture d'écran","Bonjour {{demandeur}},

Pouvez-vous joindre une capture d'écran du message d'erreur et indiquer le nom de votre poste (étiquette sur l'unité centrale) ?

Merci,
{{agent}}"],
            ['Redémarrage du poste', "Bonjour {{demandeur}},

Merci de redémarrer complètement votre poste (Démarrer > Redémarrer), puis de nous dire si le problème persiste.

{{agent}}"],
            ['Compte déverrouillé', "Bonjour {{demandeur}},

Votre compte est déverrouillé. Pensez à fermer les sessions ouvertes sur d'autres postes avec l'ancien mot de passe.

{{agent}}"],
            ['Incident général en cours', "Bonjour {{demandeur}},

Un incident général est en cours sur ce service ; nos équipes y travaillent. Votre ticket {{numero}} est rattaché à l'incident principal et vous serez informé de son rétablissement.

{{agent}}"],
        ] as [$title, $body]) {
            \App\Models\CannedResponse::query()->firstOrCreate(['title' => $title], ['body' => $body, 'shared' => true]);
        }
    }

    private function templates(): void
    {
        $sig = "\n\n— Service Système (DSI)\nSuivre votre ticket : {{url}}";
        $t = [
            ['accuse_reception', 'Accusé de réception', '[{{numero}}] Votre saisine est enregistrée', "Bonjour {{demandeur}},\n\nVotre saisine « {{titre}} » est enregistrée sous le numéro {{numero}}. Elle sera qualifiée sous 2 heures ouvrées.\nRappelez ce numéro dans toute correspondance.$sig"],
            ['prise_en_charge', 'Prise en charge', '[{{numero}}] Prise en charge par {{technicien}}', "Bonjour {{demandeur}},\n\n{{technicien}} prend en charge votre ticket {{numero}} ({{type}}, priorité {{priorite}}).\nÉchéance de résolution : {{echeance_resolution}}.$sig"],
            ['demande_information', 'Demande d\'information', '[{{numero}}] Information nécessaire', "Bonjour {{demandeur}},\n\nPour traiter votre ticket {{numero}}, nous avons besoin de l'information suivante :\n\n{{question}}\n\nRépondez depuis le portail ou en répondant à ce courriel (sans modifier l'objet).$sig"],
            ['point_avancement', 'Point d\'avancement', '[{{numero}}] Point d\'avancement', "Bonjour {{demandeur}},\n\nPoint d'avancement sur votre ticket {{numero}} « {{titre}} » :\n\n{{message}}$sig"],
            ['demande_validation', 'Demande de validation', '[{{numero}}] Validation requise', "Bonjour {{valideur}},\n\nLa demande {{numero}} « {{titre}} » de {{demandeur}} nécessite votre approbation.\nApprouvez ou refusez-la depuis SysHelpdesk : {{url}}$sig"],
            ['relance_valideur', 'Relance du valideur', '[{{numero}}] Rappel : validation en attente', "Bonjour {{valideur}},\n\nLa demande {{numero}} « {{titre}} » attend toujours votre décision : {{url}}$sig"],
            ['validation_approuvee', 'Demande approuvée', '[{{numero}}] Demande approuvée', "Bonjour {{demandeur}},\n\nVotre demande {{numero}} a été approuvée. Sa réalisation est en cours (échéance : {{echeance_resolution}}).$sig"],
            ['validation_refusee', 'Demande refusée', '[{{numero}}] Demande refusée', "Bonjour {{demandeur}},\n\nVotre demande {{numero}} a été refusée par le valideur.\nMotif : {{motif}}$sig"],
            ['resolution', 'Résolution', '[{{numero}}] Votre ticket est résolu', "Bonjour {{demandeur}},\n\nVotre ticket {{numero}} est résolu :\n\n{{solution}}\n\nMerci de confirmer la résolution depuis le portail. Sans réponse sous 2 jours ouvrés, le ticket sera clos automatiquement.$sig"],
            ['cloture', 'Clôture', '[{{numero}}] Ticket clos', "Bonjour {{demandeur}},\n\nVotre ticket {{numero}} est clos ({{motif}}).$sig"],
            ['enquete', 'Enquête de satisfaction', '[{{numero}}] Votre avis nous intéresse', "Bonjour {{demandeur}},\n\nNotez de 1 à 5 le traitement de votre ticket {{numero}} : {{url}}$sig"],
            ['reouverture', 'Réouverture', '[{{numero}}] Ticket rouvert', "Bonjour {{demandeur}},\n\nVotre ticket {{numero}} a été rouvert et est de nouveau en cours de traitement.$sig"],
            ['reorientation', 'Réorientation', '[{{numero}}] Saisine transmise à {{service}}', "Bonjour {{demandeur}},\n\nVotre saisine {{numero}} ne relève pas du Service Système. Elle a été transmise à : {{service}}.\nMotif : {{motif}}$sig"],
            ['transfert_service', 'Transfert vers un autre service', '[{{numero}}] Saisine transmise par le Service Système', "Bonjour,\n\nLe Service Système vous transmet la saisine {{numero}} « {{titre}} » de {{demandeur}}.\nMotif : {{motif}}$sig"],
            ['annulation', 'Annulation', '[{{numero}}] Saisine annulée', "Bonjour {{demandeur}},\n\nVotre saisine {{numero}} a été annulée. Motif : {{motif}}$sig"],
            ['relance_demandeur', 'Relance du demandeur', '[{{numero}}] Relance n° {{relance}} : information attendue', "Bonjour {{demandeur}},\n\nNous attendons toujours votre réponse pour traiter le ticket {{numero}}. Sans réponse après 3 relances sur 5 jours ouvrés, il sera clos.$sig"],
            ['escalade', 'Escalade', '[{{numero}}] Escalade — {{priorite}}', "Ticket {{numero}} « {{titre}} » ({{priorite}}) — {{motif}}.\nTechnicien : {{technicien}} — échéance de résolution : {{echeance_resolution}}.$sig"],
            ['alerte_p1', 'Alerte P1', '[P1] {{numero}} — {{titre}}', "INCIDENT CRITIQUE (P1)\n\n{{numero}} — {{titre}}\nDemandeur : {{demandeur}}\nPrise en compte attendue avant {{echeance_prise_en_compte}}, résolution avant {{echeance_resolution}}.$sig"],
            ['alerte_securite', 'Alerte sécurité (RSSI)', '[SÉCURITÉ] {{numero}} — {{titre}}', "Incident de sécurité signalé : {{numero}} — {{titre}}\nDemandeur : {{demandeur}} — priorité : {{priorite}}$sig"],
        ];
        foreach ($t as [$code, $label, $subject, $body]) {
            MessageTemplate::query()->firstOrCreate(['code' => $code], ['label' => $label, 'subject' => $subject, 'body' => $body]);
        }
    }
}
