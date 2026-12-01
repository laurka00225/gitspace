<?php

namespace Database\Seeders;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Department;
use App\Models\ItService;
use App\Models\KbArticle;
use App\Models\OnCallShift;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SupportGroup;
use App\Models\Ticket;
use App\Models\User;
use App\Services\SlaMonitor;
use App\Services\TicketWorkflow;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Jeu de démonstration : un compte par profil et un historique de tickets.
 * Mot de passe de tous les comptes de démonstration : DEMO_PASSWORD (.env), par défaut « Demo@2026 ».
 * Ne pas exécuter en production.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $password = env('DEMO_PASSWORD', 'Demo@2026');
        $dsi = Department::firstOrCreate(['name' => 'Service Système'], ['direction' => 'DSI', 'site' => 'Siège']);
        $compta = Department::firstOrCreate(['name' => 'Service Comptabilité'], ['direction' => 'Direction de la Comptabilité Publique', 'site' => 'Siège']);
        $tresor = Department::firstOrCreate(['name' => 'Recette générale'], ['direction' => 'Direction du Trésor', 'site' => 'Plateau']);
        $rh = Department::firstOrCreate(['name' => 'Service du Personnel'], ['direction' => 'Direction des Ressources Humaines', 'site' => 'Siège']);

        $g = SupportGroup::query()->pluck('id', 'name');
        $mk = function (string $username, string $name, array $roles, $dept, array $groups = [], ?User $manager = null, ?string $title = null, ?string $phone = null) use ($password, $g) {
            $u = User::query()->updateOrCreate(['username' => $username], [
                'name' => $name, 'email' => $username.'@dgtcp.local', 'password' => $password, 'department_id' => $dept->id,
                'manager_id' => $manager?->id, 'job_title' => $title, 'phone' => $phone ?? '07 00 00 '.str_pad((string) random_int(0, 99), 2, '0').' '.str_pad((string) random_int(0, 99), 2, '0'), 'is_local' => true, 'active' => true,
            ]);
            $u->roles()->sync(Role::query()->whereIn('code', $roles)->pluck('id'));
            $u->groups()->sync(collect($groups)->map(fn ($n) => $g[$n]));

            return $u;
        };

        $admin = $mk('admin', 'Administrateur fonctionnel', [Roles::ADMIN], $dsi, [], null, 'Administrateur SysHelpdesk');
        $resp = $mk('resp.systeme', 'Awa Koné', [Roles::RESPONSABLE, Roles::VALIDEUR], $dsi, ['N2 — Serveurs et virtualisation'], null, 'Responsable du Service Système');
        $dsiDir = $mk('dsi', 'Jean-Marc Yao', [Roles::DSI], $dsi, [], null, 'Directeur des Systèmes d\'Information');
        $rssi = $mk('rssi', 'Fatou Diabaté', [Roles::RSSI], $dsi, [], $dsiDir, 'RSSI');
        $n1a = $mk('n1.kouassi', 'Serge Kouassi', [Roles::N1], $dsi, ['N1 — Support / helpdesk'], $resp, 'Agent de support');
        $n1b = $mk('n1.traore', 'Mariam Traoré', [Roles::N1], $dsi, ['N1 — Support / helpdesk'], $resp, 'Agente de support');
        $n2s = $mk('n2.bamba', 'Ibrahim Bamba', [Roles::N2, Roles::ASTREINTE], $dsi, ['N2 — Serveurs et virtualisation', 'N2 — Sauvegarde et stockage'], $resp, 'Administrateur systèmes');
        $n2a = $mk('n2.nguessan', 'Christelle N\'Guessan', [Roles::N2, Roles::ASTREINTE], $dsi, ['N2 — Annuaire et messagerie', 'N2 — Postes et impression'], $resp, 'Administratrice annuaire et messagerie');
        $n3 = $mk('n3.prestataire', 'Expert prestataire', [Roles::N3], $dsi, ['N3 — Experts, éditeurs, prestataires'], null, 'Prestataire infogérance');
        $chef = $mk('chef.compta', 'Paul Ehouman', [Roles::VALIDEUR], $compta, [], null, 'Chef du Service Comptabilité');
        $chefT = $mk('chef.tresor', 'Aminata Coulibaly', [Roles::VALIDEUR], $tresor, [], null, 'Receveuse générale');
        $u1 = $mk('agent.konan', 'Koffi Konan', [], $compta, [], $chef, 'Comptable');
        $u2 = $mk('agent.toure', 'Salimata Touré', [], $tresor, [], $chefT, 'Caissière principale');
        $u3 = $mk('agent.assi', 'Hervé Assi', [], $rh, [], $chef, 'Gestionnaire du personnel');
        User::query()->updateOrCreate(['username' => 'syshelpdesk'], ['name' => 'SysHelpdesk (automate)', 'email' => 'syshelpdesk@dgtcp.local', 'is_local' => true, 'password' => null]);

        // Propriétaire de ressource
        ItService::query()->where('name', 'Serveurs de fichiers')->update(['owner_id' => $chef->id]);
        Setting::put('on_call_phone', '07 07 07 07 07');
        Setting::put('change_committee_user_id', (string) $resp->id);

        // Planning d'astreinte : 4 semaines
        OnCallShift::query()->delete();
        $monday = now()->startOfWeek()->setTime(17, 30);
        foreach (range(-1, 3) as $w) {
            $who = $w % 2 === 0 ? $n2s : $n2a;
            OnCallShift::create(['user_id' => $who->id, 'starts_at' => $monday->copy()->addWeeks($w), 'ends_at' => $monday->copy()->addWeeks($w + 1), 'phone' => '07 07 07 07 07']);
        }

        // Base de connaissances
        $cat = Category::query()->pluck('id', 'code');
        foreach ([
            ['Déverrouiller son compte Windows après plusieurs erreurs', 'annuaire', 'Message « compte verrouillé » à l\'ouverture de session', 'Trop de tentatives avec un mot de passe erroné', 'Patienter 30 minutes ou contacter le support au 1234. Le N1 déverrouille le compte après contrôle d\'identité.', 'publique'],
            ['Installer une imprimante réseau', 'impression', 'L\'imprimante du bureau n\'apparaît pas', 'Imprimante non ajoutée sur le poste', "1. Ouvrir Paramètres > Imprimantes.\n2. Ajouter une imprimante réseau : \\\\srv-print\\<nom>.\n3. Imprimer une page de test.", 'publique'],
            ['Boîte aux lettres pleine', 'messagerie', 'Impossible d\'envoyer des messages, alerte de quota', 'Quota de 2 Go atteint', 'Archiver les anciens messages (Fichier > Outils de nettoyage) puis vider les éléments supprimés.', 'publique'],
            ['Redémarrer le service d\'impression du serveur', 'impression', 'Les travaux restent bloqués dans la file', 'Spouleur bloqué sur srv-print', "Sur srv-print : Restart-Service Spooler.\nVider C:\\Windows\\System32\\spool\\PRINTERS si nécessaire.", 'interne'],
            ['Échec de la sauvegarde de nuit Veeam', 'sauvegarde', 'Rapport Veeam en échec', 'Espace insuffisant sur le dépôt', 'Lancer le nettoyage des points de restauration obsolètes, relancer le job, vérifier la rétention.', 'interne'],
        ] as [$title, $c, $sym, $cause, $sol, $vis]) {
            KbArticle::query()->firstOrCreate(['title' => $title], ['category_id' => $cat[$c], 'symptoms' => $sym, 'cause' => $cause, 'solution' => $sol,
                'visibility' => $vis, 'status' => 'publie', 'author_id' => $n2a->id, 'published_by' => $resp->id, 'published_at' => now(), 'reviewed_at' => now(), 'keywords' => $c]);
        }

        if (Ticket::query()->exists()) {
            return;
        }
        $this->history(compact('n1a', 'n1b', 'n2s', 'n2a', 'n3', 'resp', 'rssi', 'chef', 'u1', 'u2', 'u3'));
    }

    /** Historique simulé sur les 6 dernières semaines, en remontant le temps. */
    private function history(array $p): void
    {
        $flow = app(TicketWorkflow::class);
        $cat = Category::query()->pluck('id', 'code');
        $catalog = CatalogItem::query()->pluck('id', 'code');
        $svc = ItService::query()->pluck('id', 'name');
        $real = Carbon::now();
        $requesters = [$p['u1'], $p['u2'], $p['u3']];

        $scenarios = [
            // [jours avant, heure, titre, cat, service, impact, gravité, issue, demandeur]
            [40, '08:10', 'Messagerie inaccessible pour toute la Direction du Trésor', 'messagerie', 'Messagerie Exchange', 'B', 1, 'resolu', 1],
            [38, '10:20', 'Imprimante du 2e étage en erreur', 'impression', 'Impression centralisée', 'C', 3, 'resolu', 0],
            [37, '14:05', 'Lenteur extrême du partage COMPTA', 'partage', 'Serveurs de fichiers', 'C', 2, 'resolu', 0],
            [35, '09:00', 'Poste qui redémarre en boucle', 'poste', null, 'D', 2, 'resolu', 2],
            [33, '11:30', 'Sauvegarde de nuit en échec sur SRV-FIC01', 'sauvegarde', 'Sauvegarde Veeam', 'C', 3, 'resolu', 0],
            [31, '15:45', 'Message d\'erreur à l\'ouverture d\'Outlook', 'messagerie', 'Messagerie Exchange', 'D', 3, 'resolu', 1],
            [28, '08:30', 'Partage RH inaccessible', 'partage', 'Serveurs de fichiers', 'B', 2, 'resolu_tard', 2],
            [26, '16:10', 'Virus détecté sur un poste de la caisse', 'securite', 'Antivirus / EDR', 'D', 3, 'resolu', 1],
            [21, '09:15', 'Impossible d\'imprimer en couleur', 'impression', 'Impression centralisée', 'D', 4, 'resolu', 0],
            [19, '10:00', 'Lenteur du partage COMPTA (récurrent)', 'partage', 'Serveurs de fichiers', 'B', 2, 'resolu', 0],
            [17, '13:20', 'Accès lent au serveur de fichiers', 'partage', 'Serveurs de fichiers', 'C', 2, 'resolu', 2],
            [12, '07:45', 'Hyperviseur ESX02 injoignable', 'serveur', 'Hyperviseurs VMware', 'A', 1, 'resolu', 1],
            [8, '09:40', 'Écran noir au démarrage', 'poste', null, 'D', 3, 'en_cours', 2],
            [5, '11:10', 'Synchronisation de l\'agenda partagé impossible', 'messagerie', 'Messagerie Exchange', 'C', 3, 'attente', 1],
            [3, '14:30', 'Erreur d\'authentification sur l\'application de paie', 'annuaire', 'Active Directory', 'C', 2, 'en_cours', 2],
            [1, '08:05', 'Clavier défectueux', 'poste', null, 'D', 4, 'nouveau', 0],
            [0, null, 'Serveur de fichiers SRV-FIC01 saturé', 'partage', 'Serveurs de fichiers', 'A', 2, 'p1_ouvert', 0],
        ];

        foreach ($scenarios as $i => [$days, $hour, $title, $c, $service, $impact, $gravity, $outcome, $req]) {
            $at = $days === 0 ? $real->copy()->subMinutes(25) : $real->copy()->subDays($days)->setTimeFromTimeString($hour);
            if ($at->isWeekend()) {
                $at->next(Carbon::MONDAY)->setTimeFromTimeString($hour ?? '09:00');
            }
            Carbon::setTestNow($at);
            $n1 = $i % 2 ? $p['n1a'] : $p['n1b'];
            auth()->setUser($n1);
            $t = $flow->create(['title' => $title, 'description' => $title.'. Constaté ce jour, plusieurs collègues concernés.', 'category_id' => $cat[$c],
                'it_service_id' => $service ? $svc[$service] : null, 'requester_id' => $requesters[$req]->id, 'channel' => ['portail', 'telephone', 'courriel'][$i % 3]], $n1);
            if ($outcome === 'nouveau') {
                continue;
            }
            Carbon::setTestNow($at->copy()->addMinutes(12));
            $flow->qualify($t, ['type' => 'incident', 'category_id' => $cat[$c], 'impact' => $impact, 'gravity' => $gravity, 'it_service_id' => $service ? $svc[$service] : null], $n1);
            $t->refresh();
            $tech = in_array($c, ['poste', 'impression'], true) && $t->priority !== 'P1' ? $n1 : (in_array($c, ['messagerie', 'annuaire'], true) ? $p['n2a'] : $p['n2s']);
            Carbon::setTestNow($at->copy()->addMinutes($t->priority === 'P1' ? 10 : 20));
            if ($tech !== $n1) {
                auth()->setUser($tech);
            }
            $flow->takeCharge($t, $tech);
            $flow->start($t, $tech);
            if ($outcome === 'p1_ouvert') {
                $flow->note($t, 'Purge des fichiers temporaires en cours, extension du volume demandée.', true, 15, $tech);
                continue;
            }
            if ($outcome === 'attente') {
                $flow->suspend($t, 'demandeur', 'Information complémentaire demandée', $tech, 'Pouvez-vous préciser le nom de l\'agenda partagé et l\'heure de la dernière synchronisation réussie ?');
                continue;
            }
            if ($outcome === 'en_cours') {
                $flow->note($t, 'Diagnostic en cours : journaux système analysés.', false, 30, $tech);
                continue;
            }
            $mins = ['P1' => 150, 'P2' => 300, 'P3' => 900, 'P4' => 1500][$t->priority];
            if ($outcome === 'resolu_tard') {
                $mins *= 2;
            }
            if ($t->priority === 'P1') {
                Carbon::setTestNow($at->copy()->addMinutes(60));
                $flow->workaround($t, 'Bascule des utilisateurs sur le serveur de secours.', $tech);
            }
            Carbon::setTestNow(app(\App\Services\BusinessCalendar::class)->add($at, $mins, $t->sla_calendar));
            $flow->resolve($t, ['cause' => 'Cause identifiée après analyse des journaux.', 'solution' => 'Correctif appliqué et service vérifié avec le demandeur.',
                'downtime_minutes' => $t->priority === 'P1' ? 95 : null], $tech);
            Carbon::setTestNow(Carbon::now()->addHours(2));
            $t->refresh();
            $flow->requesterDecision($t, true, null, $t->requester);
            $t->refresh();
            if ($t->survey) {
                $t->survey->update(['rating' => [5, 4, 4, 5, 3][$i % 5], 'answered_at' => Carbon::now()->addHour()]);
            }
        }

        // Demandes de service
        $requests = [
            [20, '09:30', 'Création de compte pour une nouvelle comptable', 'compte', ['nature' => 'arrivee', 'agent_nom' => 'Adjoua Brou', 'agent_service' => 'Comptabilité', 'date_arrivee' => $real->copy()->subDays(15)->toDateString()], 0, 'realisee'],
            [10, '10:00', 'Accès en écriture au partage COMPTA', 'droits', ['ressource' => '\\\\srv-fic01\\COMPTA', 'proprietaire_id' => $p['chef']->id, 'type_acces' => 'Lecture / écriture'], 2, 'realisee'],
            [2, '15:00', 'Installation de Notepad++', 'installation', ['logiciel' => 'Notepad++', 'hors_catalogue' => false], 0, 'en_cours'],
            [1, '09:20', 'Installation d\'un logiciel de cartographie', 'installation', ['logiciel' => 'QGIS', 'hors_catalogue' => true], 1, 'validation'],
            [0, null, 'Accès à la boîte fonctionnelle Caisse', 'droits', ['ressource' => 'caisse@dgtcp.local', 'proprietaire_id' => $p['chef']->id, 'type_acces' => 'Lecture'], 1, 'validation'],
        ];
        foreach ($requests as [$days, $hour, $title, $code, $form, $req, $outcome]) {
            $at = $days === 0 ? $real->copy()->subMinutes(40) : $real->copy()->subDays($days)->setTimeFromTimeString($hour);
            if ($at->isWeekend()) {
                $at->next(Carbon::MONDAY)->setTimeFromTimeString($hour ?? '09:00');
            }
            Carbon::setTestNow($at);
            auth()->setUser($requesters[$req]);
            $t = $flow->create(['title' => $title, 'description' => $title, 'catalog_item_id' => $catalog[$code], 'form_data' => $form], $requesters[$req]);
            Carbon::setTestNow($at->copy()->addMinutes(15));
            auth()->setUser($p['n1a']);
            $flow->qualify($t, ['type' => 'demande', 'category_id' => $t->category_id, 'catalog_item_id' => $catalog[$code]], $p['n1a']);
            $t->refresh();
            if ($outcome === 'validation') {
                continue;
            }
            if ($t->status === Ticket::ATTENTE_VALIDATION) {
                Carbon::setTestNow($at->copy()->addHours(2));
                $approver = $t->approvals()->first()->approver;
                $flow->decide($t, true, null, $approver);
                $t->refresh();
            }
            Carbon::setTestNow(Carbon::now()->addMinutes(30));
            $flow->takeCharge($t, $p['n2a']);
            $flow->start($t, $p['n2a']);
            if ($outcome === 'en_cours') {
                continue;
            }
            Carbon::setTestNow(Carbon::now()->addHours(5));
            $flow->resolve($t, ['solution' => 'Réalisé conformément à la demande.'], $p['n2a']);
            Carbon::setTestNow(Carbon::now()->addHours(1));
            $t->refresh();
            $flow->requesterDecision($t, true, 'Merci', $t->requester);
        }

        Carbon::setTestNow();
        auth()->forgetUser();
        app(SlaMonitor::class)->run();
    }
}
