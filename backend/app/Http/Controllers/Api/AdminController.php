<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\ItService;
use App\Models\MessageTemplate;
use App\Models\OutgoingMessage;
use App\Models\PriorityMatrix;
use App\Models\Reason;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SlaPolicy;
use App\Models\Software;
use App\Models\Supplier;
use App\Models\SupportGroup;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Paramétrage (EF-130 à EF-133). Chaque modification est tracée dans le journal d'audit.
 */
class AdminController extends Controller
{
    private function resources(): array
    {
        return [
            'departments' => [Department::class, ['name' => 'required|string|max:150', 'direction' => 'nullable|string|max:150', 'site' => 'nullable|string|max:150', 'active' => 'boolean']],
            'groups' => [SupportGroup::class, ['name' => 'required|string|max:150', 'level' => 'required|in:N1,N2,N3', 'email' => 'nullable|email', 'active' => 'boolean', 'user_ids' => 'array', 'user_ids.*' => 'exists:users,id']],
            'categories' => [Category::class, ['code' => 'required|string|max:40', 'name' => 'required|string|max:150', 'is_security' => 'boolean', 'default_group_id' => 'nullable|exists:support_groups,id', 'active' => 'boolean', 'sort' => 'integer']],
            'services' => [ItService::class, ['name' => 'required|string|max:150', 'category_id' => 'nullable|exists:categories,id', 'critical' => 'boolean', 'owner_id' => 'nullable|exists:users,id', 'active' => 'boolean']],
            'suppliers' => [Supplier::class, ['name' => 'required|string|max:150', 'contact' => 'nullable|string|max:150', 'email' => 'nullable|email', 'phone' => 'nullable|string|max:40', 'contract' => 'nullable|string|max:250', 'active' => 'boolean']],
            'reasons' => [Reason::class, ['type' => 'required|in:suspension,closure,cancellation,redirection', 'label' => 'required|string|max:150', 'email' => 'nullable|email', 'active' => 'boolean']],
            'catalog' => [CatalogItem::class, ['code' => 'required|string|max:40', 'name' => 'required|string|max:150', 'examples' => 'nullable|string', 'description' => 'nullable|string',
                'form_fields' => 'nullable|array', 'ack_minutes' => 'required|integer|min:1', 'realization_minutes' => 'nullable|integer|min:1',
                'approval' => 'required|in:none,manager,resource_owner,hierarchy,system_manager,change_committee,if_off_catalog', 'identity_check' => 'boolean',
                'category_id' => 'nullable|exists:categories,id', 'default_group_id' => 'nullable|exists:support_groups,id', 'active' => 'boolean', 'sort' => 'integer']],
            'software' => [Software::class, ['name' => 'required|string|max:150', 'version' => 'nullable|string|max:50', 'publisher' => 'nullable|string|max:150', 'active' => 'boolean']],
            'holidays' => [Holiday::class, ['date' => 'required|date', 'label' => 'required|string|max:150']],
            'templates' => [MessageTemplate::class, ['code' => 'required|string|max:60', 'label' => 'required|string|max:150', 'subject' => 'required|string|max:250', 'body' => 'required|string']],
            'announcements' => [Announcement::class, ['message' => 'required|string|max:250', 'level' => 'required|in:info,warning,critical', 'ticket_id' => 'nullable|exists:tickets,id',
                'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date', 'active' => 'boolean']],
        ];
    }

    private function resource(string $name): array
    {
        return $this->resources()[$name] ?? abort(404);
    }

    public function list(Request $r, string $resource)
    {
        [$class] = $this->resource($resource);
        $q = $class::query();
        if ($resource === 'groups') {
            $q->with('users:id,name');
        }
        if ($resource === 'holidays') {
            return $q->orderBy('date')->get();
        }

        return $q->orderBy($resource === 'templates' ? 'code' : (in_array($resource, ['categories', 'catalog'], true) ? 'sort' : 'id'))->get();
    }

    public function store(Request $r, string $resource)
    {
        [$class, $rules] = $this->resource($resource);
        $d = $r->validate($rules);
        $m = $class::create(collect($d)->except('user_ids')->all() + ($resource === 'announcements' ? ['created_by' => $r->user()->id] : []));
        if ($resource === 'groups') {
            $m->users()->sync($d['user_ids'] ?? []);
        }
        $this->flush($resource);
        Audit::log("parametrage_{$resource}_creation", $m, null, $d);

        return response()->json($m, 201);
    }

    public function update(Request $r, string $resource, int $id)
    {
        [$class, $rules] = $this->resource($resource);
        $m = $class::findOrFail($id);
        $d = $r->validate($rules);
        $old = $m->only(array_keys($d));
        $m->update(collect($d)->except('user_ids')->all());
        if ($resource === 'groups' && array_key_exists('user_ids', $d)) {
            $old['user_ids'] = $m->users()->pluck('users.id')->all();
            $m->users()->sync($d['user_ids']);
        }
        $this->flush($resource);
        Audit::log("parametrage_{$resource}_modification", $m, $old, $d);

        return $m;
    }

    public function destroy(string $resource, int $id)
    {
        [$class] = $this->resource($resource);
        $m = $class::findOrFail($id);
        try {
            $m->delete();
        } catch (\Illuminate\Database\QueryException) {
            abort(422, 'Élément utilisé : désactivez-le plutôt que de le supprimer.');
        }
        Audit::log("parametrage_{$resource}_suppression", $m, $m->toArray());

        return response()->noContent();
    }

    private function flush(string $resource): void
    {
        Setting::flush();
    }

    // ------------------------------------------------------------------ Paramètres, matrice, délais

    public function settings()
    {
        return [
            'settings' => collect(Setting::DEFAULTS)->map(fn ($v, $k) => Setting::get($k)),
            'matrix' => PriorityMatrix::query()->orderBy('impact')->orderBy('gravity')->get(),
            'sla' => SlaPolicy::query()->orderByDesc('effective_from')->orderBy('priority')->get(),
        ];
    }

    public function updateSettings(Request $r)
    {
        $d = $r->validate(['settings' => 'required|array']);
        foreach ($d['settings'] as $k => $v) {
            if (! array_key_exists($k, Setting::DEFAULTS)) {
                continue;
            }
            $old = Setting::get($k);
            if ((string) $old !== (string) $v) {
                Setting::put($k, $v === null ? null : (string) $v);
                Audit::log('parametre_modifie', null, [$k => $old], [$k => $v]);
            }
        }

        return $this->settings();
    }

    public function updateMatrix(Request $r)
    {
        $d = $r->validate(['matrix' => 'required|array|size:16', 'matrix.*.impact' => 'required|in:A,B,C,D', 'matrix.*.gravity' => 'required|integer|between:1,4',
            'matrix.*.priority' => 'required|in:P1,P2,P3,P4', 'reference' => 'nullable|string|max:100', 'version' => 'nullable|string|max:20']);
        $old = PriorityMatrix::query()->get(['impact', 'gravity', 'priority'])->toArray();
        DB::transaction(function () use ($d) {
            foreach ($d['matrix'] as $c) {
                PriorityMatrix::query()->updateOrCreate(['impact' => $c['impact'], 'gravity' => $c['gravity']], ['priority' => $c['priority']]);
            }
        });
        if (! empty($d['reference'])) {
            Setting::put('matrix_reference', $d['reference']);
        }
        if (! empty($d['version'])) {
            Setting::put('matrix_version', $d['version']);
        }
        Audit::log('matrice_modifiee', null, ['matrix' => $old], $d);

        return $this->settings();
    }

    /** EF-39 : nouveaux délais avec date d'effet (revue trimestrielle). */
    public function updateSla(Request $r)
    {
        $d = $r->validate(['effective_from' => 'required|date', 'policies' => 'required|array|min:1',
            'policies.*.priority' => 'required|in:P1,P2,P3,P4', 'policies.*.ack_minutes' => 'required|integer|min:1',
            'policies.*.workaround_minutes' => 'nullable|integer|min:1', 'policies.*.resolution_minutes' => 'required|integer|min:1',
            'policies.*.update_minutes' => 'nullable|integer|min:1', 'policies.*.calendar' => 'required|in:business,24x7']);
        foreach ($d['policies'] as $p) {
            SlaPolicy::query()->updateOrCreate(['priority' => $p['priority'], 'effective_from' => $d['effective_from']], $p);
        }
        Audit::log('delais_modifies', null, null, $d);

        return $this->settings();
    }

    // ------------------------------------------------------------------ Utilisateurs et rôles (EF-130)

    public function users(Request $r)
    {
        return User::query()->with('roles:id,code', 'groups:id,name', 'department:id,name', 'manager:id,name')
            ->when($r->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$r->input('q').'%')->orWhere('username', 'like', '%'.$r->input('q').'%')))
            ->orderBy('name')->paginate(50);
    }

    private function userRules(?User $u = null): array
    {
        return [
            'name' => 'required|string|max:150',
            'username' => ['required', 'string', 'max:100', Rule::unique('users')->ignore($u?->id)],
            'email' => ['required', 'email', Rule::unique('users')->ignore($u?->id)],
            'phone' => 'nullable|string|max:40', 'job_title' => 'nullable|string|max:150',
            'department_id' => 'nullable|exists:departments,id', 'manager_id' => 'nullable|exists:users,id',
            'is_local' => 'boolean', 'active' => 'boolean',
            'password' => 'nullable|string|min:10',
            'roles' => 'array', 'roles.*' => 'exists:roles,code',
            'group_ids' => 'array', 'group_ids.*' => 'exists:support_groups,id',
        ];
    }

    public function storeUser(Request $r)
    {
        $d = $r->validate($this->userRules());
        $u = User::create(collect($d)->except('roles', 'group_ids')->all());
        $u->roles()->sync(Role::query()->whereIn('code', $d['roles'] ?? [])->pluck('id'));
        $u->groups()->sync($d['group_ids'] ?? []);
        Audit::log('utilisateur_cree', $u, null, collect($d)->except('password')->all());

        return response()->json($u->load('roles', 'groups'), 201);
    }

    public function updateUser(Request $r, User $user)
    {
        $d = $r->validate($this->userRules($user));
        $old = $user->only('name', 'email', 'active', 'department_id', 'manager_id') + ['roles' => $user->roles()->pluck('code')->all(), 'groups' => $user->groupIds()];
        if (empty($d['password'])) {
            unset($d['password']);
        }
        abort_if($user->id === $r->user()->id && array_key_exists('active', $d) && ! $d['active'], 422, 'Vous ne pouvez pas désactiver votre propre compte.');
        $user->update(collect($d)->except('roles', 'group_ids')->all());
        if (array_key_exists('roles', $d)) {
            $user->roles()->sync(Role::query()->whereIn('code', $d['roles'])->pluck('id'));
        }
        if (array_key_exists('group_ids', $d)) {
            $user->groups()->sync($d['group_ids']);
        }
        if (! $user->active) {
            $user->tokens()->delete();
        }
        Audit::log('utilisateur_modifie', $user, $old, collect($d)->except('password')->all());

        return $user->load('roles', 'groups');
    }

    /** Synchronisation de l'annuaire (EF-130, ENF-01). */
    public function syncAd()
    {
        if (! config('services.ldap.enabled') || ! function_exists('ldap_connect')) {
            return response()->json(['message' => 'Annuaire non configuré : activez LDAP_ENABLED et l\'extension PHP ldap sur le serveur.'], 422);
        }
        $count = \Illuminate\Support\Facades\Artisan::call('helpdesk:sync-ad');

        return ['message' => 'Synchronisation lancée', 'output' => \Illuminate\Support\Facades\Artisan::output()];
    }

    public function audit(Request $r)
    {
        return AuditLog::query()->with('user:id,name')
            ->when($r->filled('action'), fn ($q) => $q->where('action', 'like', '%'.$r->input('action').'%'))
            ->when($r->filled('user_id'), fn ($q) => $q->where('user_id', $r->input('user_id')))
            ->latest('id')->paginate(50);
    }

    public function outgoing()
    {
        return OutgoingMessage::query()->latest('id')->paginate(50);
    }
}
