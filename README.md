# SysHelpdesk

Application de gestion des incidents et des demandes adressés au Service Système (DSI — DGTCP),
réalisée d'après le *Cahier des charges SysHelpdesk v1.0* et la *Procédure de gestion des incidents informatiques* du 27/11/2026.

| Dossier | Contenu |
|---|---|
| `backend/` | API REST Laravel 13 (PHP ≥ 8.3), base MySQL / MariaDB, authentification par jeton (Sanctum) |
| `frontend/` | Interface Angular 22 (composants autonomes, signaux), en français, responsive |

## Fonctionnalités

- **Saisines** : portail du demandeur (incident ou demande du catalogue, formulaires spécifiques, pièces jointes), saisie par le N1 pour un tiers (téléphone, visite, courrier, heure réelle tracée), courriel entrant et alertes de supervision (`POST /api/inbound/email`, `POST /api/inbound/monitoring`, en-tête `X-Inbound-Token`). Numéro unique `SYS-AAAA-000123`, accusé de réception, détection des doublons, suggestions d'articles.
- **Qualification et priorité** : incident / demande, catégorie, matrice impact × gravité paramétrable (annexe A), règle du doute, incidents de sécurité (gravité ≥ Élevé, Critique si propagation, RSSI alerté), abaissement d'un P1 réservé au Responsable Système, révision justifiée et historisée.
- **Délais** : calendrier ouvré (7 h 30 – 17 h 30, lundi–vendredi, jours fériés) et 24 h/24 pour les P1 ; échéances de qualification, prise en compte, contournement, résolution et point d'avancement ; suspensions (attente demandeur / fournisseur) avec motif ; indicateur visuel (dans les temps / à risque / dépassé).
- **Escalades** : fonctionnelle N1 → N2 → N3 avec diagnostic obligatoire, fournisseur ; automatique à 75 % du délai ; hiérarchique selon l'annexe D (P1 : Responsable immédiatement, DSI à 30 min, Direction générale à 2 h ; P2 : Responsable à 1 h, DSI si dépassé ; P3/P4 : Responsable si dépassé) ; astreinte hors heures ouvrées (courriel, notification, SMS si passerelle).
- **Validations préalables** : chef de service, propriétaire de la ressource, hiérarchie, Responsable Système, comité des changements ; relances, délégation ; délai de réalisation à partir de l'approbation.
- **Résolution et clôture** : cause + solution obligatoires, validation par le demandeur, clôture tacite à 2 jours ouvrés, relances puis clôture après 3 relances sur 5 jours ouvrés, réouverture sous 5 jours, enquête de satisfaction.
- **Problèmes et rapports d'incident** : problème et rapport (2 jours ouvrés) créés après un P1 ou 3 P2 en 30 jours ; rapport exportable en PDF et validé par le Responsable Système.
- **Base de connaissances** : articles internes ou publics, brouillon → publication (N2 / Responsable), liens avec les tickets, capitalisation depuis un ticket.
- **Tableaux de bord** : opérationnel temps réel ; indicateurs de la §9 par mois et par priorité, objectif 90 %, disponibilité des services critiques, rapport mensuel PDF / Excel (CSV), revue trimestrielle ; export des listes.
- **Administration** : utilisateurs et profils, groupes, référentiels, catalogue, délais (avec date d'effet), matrice, jours fériés, modèles de messages, bandeau d'information, paramètres ; journal d'audit non modifiable, journal des messages envoyés.

## Version 2 — fonctions des helpdesks du marché et application mobile

Inspirées des outils de référence (Zendesk, Freshservice, Jira Service Management, ServiceNow) :

- **Réponses types** (macros) partagées ou personnelles, insérées en un clic avec variables (`{{demandeur}}`, `{{numero}}`, `{{agent}}`…).
- **Étiquettes** libres sur les tickets, filtrables dans les listes.
- **Abonnés** : un agent peut suivre un ticket ; le demandeur peut mettre un collègue en copie. Les abonnés sont notifiés de chaque réponse et changement de statut.
- **Mentions @identifiant** dans les notes internes (notification du collègue mentionné).
- **Affectation automatique** au membre du groupe le moins chargé (paramètre `auto_assign`).
- **Actions groupées** dans la liste (prendre en charge, affecter, étiqueter, suivre).
- **Vue Kanban** par étape de traitement.
- **Fusion de doublons** dans un ticket principal (demandeur abonné, pièces jointes déplacées).
- **Détection de collision** : « X consulte / rédige une réponse » et rafraîchissement automatique quand un autre intervenant modifie le ticket.
- **Barre de progression** du ticket pour le demandeur (Reçu → Validé → Pris en charge → Résolu → Clos).
- **Palette de commandes** `Ctrl + K` : recherche instantanée de tickets et d'articles, navigation clavier.
- **Thème sombre**, **notifications du bureau** (navigateur).

### Application Android (`frontend/android`, Capacitor 8)

- Même application que le web, avec barre de navigation basse, adresse du serveur configurable à la première ouverture.
- **Connexion par empreinte digitale ou reconnaissance faciale** : après une première connexion par mot de passe, la session (jeton de 30 jours) est chiffrée par une clé de l'Android Keystore et n'est rendue qu'après authentification biométrique (`SysBiometricPlugin.java`). Verrouillage automatique après 5 minutes en arrière-plan.
- **Notifications** : notifications Android locales pour chaque nouvelle alerte (affectation, P1, escalade, validation, réponse…) tant que l'application est ouverte ou en arrière-plan récent ; **notifications push** même application fermée dès que Firebase est configuré :
  1. créer un projet Firebase, y ajouter l'application Android `ci.dgtcp.dsi.syshelpdesk` et déposer `google-services.json` dans `frontend/android/app/` ;
  2. déposer le compte de service (clé JSON) dans `backend/storage/app/firebase/service-account.json` ;
  3. reconstruire l'APK. Ces deux fichiers sont secrets et exclus du dépôt git.

Construction de l'APK (outils Android sur E: via `E:\DEV\Tools\android\env-android.ps1`) :

```powershell
. E:\DEV\Tools\android\env-android.ps1
cd frontend
npm run build:android
cd android
.\gradlew.bat assembleDebug    # app\build\outputs\apk\debug\app-debug.apk
```

Le téléphone doit joindre le serveur de l'API (réseau interne ou VPN) : saisir son adresse, par exemple `http://helpdesk.dgtcp.local`, à l'écran de connexion.

## Profils et droits

Le contrôle d'accès est appliqué **côté serveur** (`app/Models/Ticket.php::scopeVisibleTo`, `app/Services/TicketAbilities.php`, middleware `role:`) ; l'interface ne fait qu'afficher les actions autorisées.

| Profil (code) | Accès |
|---|---|
| Demandeur (tout utilisateur) | ses tickets, portail, articles publics, validation de la résolution, enquête |
| Valideur (`valideur`) | demandes à approuver (ou déléguées) |
| Agent N1 (`agent_n1`) | tous les tickets hors sécurité, saisie pour un tiers, qualification, réorientation, annulation |
| Technicien N2 (`technicien_n2`) | tickets de ses groupes, résolution, publication d'articles, problèmes |
| Intervenant N3 (`intervenant_n3`) | tickets qui lui sont transférés |
| Astreinte (`astreinte`) | alertes P1 hors heures ouvrées |
| Responsable Système (`responsable_systeme`) | tout, abaissement des P1, validation des rapports, délais, astreinte, bandeau |
| RSSI (`rssi`) | tickets de sécurité (pilotage, isolement) et lecture de tous les tickets |
| DSI / Direction (`dsi`) | tableaux de bord et indicateurs (lecture seule) |
| Administrateur (`admin`) | paramétrage complet, utilisateurs, audit |

Les tickets de sécurité ne sont visibles que du demandeur, des intervenants du groupe affecté, du RSSI et du Responsable Système.

## Installation

### Base de données

```sql
CREATE DATABASE syshelpdesk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'syshelpdesk'@'localhost' IDENTIFIED BY '<mot de passe>';
GRANT ALL PRIVILEGES ON syshelpdesk.* TO 'syshelpdesk'@'localhost';
-- pour les tests automatisés
CREATE DATABASE syshelpdesk_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON syshelpdesk_test.* TO 'syshelpdesk'@'localhost';
```

### Back-end

```powershell
cd backend
composer install
copy .env.example .env      # puis renseigner DB_*, MAIL_*, APP_URL, FRONTEND_URL
php artisan key:generate
php artisan migrate --seed  # paramétrage de référence (+ jeu de démonstration en local)
php artisan serve --port=8000
```

- Paramétrage seul (production) : `php artisan db:seed --class=ReferenceSeeder`.
- Jeu de démonstration (`DemoSeeder`, environnement `local`) : un compte par profil, mot de passe `DEMO_PASSWORD` (par défaut `Demo@2026`) — `resp.systeme`, `n1.kouassi`, `n2.bamba`, `n3.prestataire`, `rssi`, `dsi`, `admin`, `chef.compta`, `agent.konan`…
- **Tâche planifiée obligatoire** (échéances, escalades, relances, clôtures automatiques chaque minute) : planificateur Windows ou cron lançant `php artisan schedule:run` toutes les minutes (ou `php artisan schedule:work` en développement).
- Active Directory : `LDAP_ENABLED=true`, `LDAP_HOST`, `LDAP_DOMAIN`, et pour la synchronisation `LDAP_BASE_DN`, `LDAP_BIND_USER`, `LDAP_BIND_PASSWORD` (extension PHP `ldap` requise). Sans AD, les comptes sont locaux.
- Messagerie : variables `MAIL_*` de Laravel (SMTP Exchange). En développement, `MAIL_MAILER=log`.
- SMS : `SMS_GATEWAY_URL` (POST `{to, message}`), sinon les SMS sont seulement tracés.
- Intégrations entrantes : `INBOUND_TOKEN` (obligatoire, différent de `change-me`).

### Front-end

```powershell
cd frontend
npm install
npx ng serve            # http://localhost:4200, /api redirigé vers http://127.0.0.1:8000 (proxy.conf.json)
npx ng build            # production : dist/frontend/browser
```

En production, servir `dist/frontend/browser` et `backend/public` sous le même nom de domaine (le front appelle `/api`), en HTTPS.

## Tests

```powershell
cd backend
php artisan test
```

32 tests, dont les **10 scénarios de recette bloquants** du cahier des charges (`tests/Feature/RecetteTest.php`) et le décompte des heures ouvrées (`tests/Unit/BusinessCalendarTest.php`) et les fonctions v2 (`tests/Feature/WorkspaceTest.php`). Ils utilisent la base `syshelpdesk_test` (voir `phpunit.xml`).

## Choix provisoires sur les points ouverts (§11 du cahier des charges)

Les délais sont stockés **en minutes** et modifiables dans *Administration → Délais et matrice* (nouvelle version avec date d'effet) :

1. 1 jour ouvré = 600 min (10 h) ; P2 « 8 h ouvrées » = 480 min.
2. P1 décompté en temps calendaire (24 h/24) : résolution 4 h calendaires.
3. Étapes du processus : le parcours suit les 8 étapes décrites dans le texte de la Procédure.
4. Comité des changements : valideur unique désigné (paramètre `change_committee_user_id`, à défaut le Responsable Système).
5. Portail ouvert à tous les agents ; saisie N1 pour les autres canaux.
6. Volumétrie : 300 demandeurs, 1 000 tickets/mois (à confirmer).
7. Jours fériés 2026–2027 préchargés ; dates des fêtes religieuses à confirmer chaque année.
