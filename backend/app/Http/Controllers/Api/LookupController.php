<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\ItService;
use App\Models\KbArticle;
use App\Models\PriorityMatrix;
use App\Models\Reason;
use App\Models\Setting;
use App\Models\Software;
use App\Models\Supplier;
use App\Models\SupportGroup;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Http\Request;

class LookupController extends Controller
{
    /** Référentiels utiles aux formulaires. */
    public function index(Request $r)
    {
        $agent = $r->user()->isAgent();
        $data = [
            'categories' => Category::query()->where('active', true)->orderBy('sort')->get(['id', 'code', 'name', 'is_security']),
            'catalog' => CatalogItem::query()->where('active', true)->orderBy('sort')->get(['id', 'code', 'name', 'examples', 'description', 'form_fields', 'approval', 'identity_check', 'ack_minutes', 'realization_minutes', 'category_id']),
            'services' => ItService::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'critical', 'category_id']),
            'software' => Software::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'version']),
            'statuses' => Ticket::STATUS_LABELS,
            'impacts' => [
                ['code' => 'A', 'label' => 'Majeur', 'help' => 'DGTCP entière, plusieurs directions ou sites, ou service critique'],
                ['code' => 'B', 'label' => 'Significatif', 'help' => 'Une direction, un site, un service très utilisé'],
                ['code' => 'C', 'label' => 'Modéré', 'help' => 'Un service, un bureau, un groupe restreint'],
                ['code' => 'D', 'label' => 'Négligeable', 'help' => 'Un utilisateur ou un équipement isolé'],
            ],
            'gravities' => [
                ['code' => 1, 'label' => 'Critique', 'help' => 'Service totalement indisponible, aucune solution de contournement'],
                ['code' => 2, 'label' => 'Élevé', 'help' => 'Fonction importante dégradée ou indisponible'],
                ['code' => 3, 'label' => 'Moyen', 'help' => 'Gêne réelle mais le travail peut continuer'],
                ['code' => 4, 'label' => 'Faible', 'help' => 'Gêne mineure, sans effet sur l\'activité'],
            ],
            'roles' => Roles::LABELS,
        ];
        if ($agent) {
            $data += [
                'groups' => SupportGroup::query()->where('active', true)->with('users:id,name')->orderBy('level')->orderBy('name')->get(['id', 'name', 'level']),
                'suppliers' => Supplier::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
                'reasons' => Reason::query()->where('active', true)->get(['id', 'type', 'label']),
                'matrix' => PriorityMatrix::query()->get(['impact', 'gravity', 'priority']),
                'matrix_reference' => Setting::get('matrix_reference').' v'.Setting::get('matrix_version'),
                'agents' => User::query()->where('active', true)->whereHas('roles', fn ($q) => $q->whereIn('code', Roles::AGENTS))->orderBy('name')->get(['id', 'name']),
            ];
        }

        return $data;
    }

    public function users(Request $r)
    {
        // Annuaire : les agents voient les coordonnées, les demandeurs seulement le nom et le service
        // (choix du propriétaire d'une ressource, d'un délégué)
        $full = $r->user()->isAgent() || $r->user()->hasRole(Roles::ADMIN);
        $q = trim((string) $r->input('q'));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $s = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';

        return User::query()->with('department:id,name,direction,site')->where('active', true)->where('username', '!=', 'syshelpdesk')
            ->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('username', 'like', $s)->orWhere('email', 'like', $s))
            ->orderBy('name')->limit(20)
            ->get($full ? ['id', 'name', 'username', 'email', 'phone', 'department_id'] : ['id', 'name', 'username', 'department_id']);
    }

    /** Page d'accueil du portail : auto-assistance et informations (EF-102, EF-96, EF-114). */
    public function portal(Request $r)
    {
        $u = $r->user();
        $mine = Ticket::query()->where(fn ($q) => $q->where('requester_id', $u->id)->orWhere('beneficiary_id', $u->id));

        return [
            'counts' => [
                'open' => (clone $mine)->whereNotIn('status', Ticket::DONE)->count(),
                'to_validate' => (clone $mine)->where('status', Ticket::RESOLU)->count(),
                'waiting_me' => (clone $mine)->where('status', Ticket::ATTENTE_DEMANDEUR)->count(),
                'closed' => (clone $mine)->whereIn('status', Ticket::FINAL)->count(),
            ],
            'surveys' => (clone $mine)->whereHas('survey', fn ($s) => $s->whereNull('answered_at'))->get(['id', 'number', 'title']),
            'articles' => KbArticle::query()->where('status', 'publie')->where('visibility', 'publique')->orderByDesc('views')->limit(6)->get(['id', 'title', 'category_id']),
            'service_email' => Setting::get('service_email'),
        ];
    }
}
