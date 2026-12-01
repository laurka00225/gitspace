<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Services\Notifier;
use App\Support\Roles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['login' => 'required|string|max:190', 'password' => 'required|string|max:190', 'device' => 'nullable|string|max:150']);
        $login = trim($data['login']);
        $user = User::query()->where('username', $login)->orWhere('email', $login)->first();

        $ok = false;
        if ($user && ! $user->is_local && config('services.ldap.enabled')) {
            $ok = $this->ldapBind($user->username, $data['password']);
        } elseif ($user && $user->password) {
            $ok = Hash::check($data['password'], $user->password);
        } elseif (! $user && config('services.ldap.enabled') && $this->ldapBind($login, $data['password'])) {
            // Premier accès d'un agent de l'annuaire : compte créé avec le profil demandeur
            $user = User::create(['name' => $login, 'username' => $login, 'email' => $login.'@'.strtolower((string) config('services.ldap.domain')).'.local', 'is_local' => false]);
            $ok = true;
        }

        if (! $ok || ! $user?->active) {
            Audit::log('connexion_echec', null, null, ['login' => $login]);
            throw ValidationException::withMessages(['login' => 'Identifiant ou mot de passe incorrect.']);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('connexion', $user, null, null, $user->id);
        // Application mobile : jeton longue durée (30 jours), déverrouillé localement par l'empreinte
        $token = ! empty($data['device'])
            ? $user->createToken('mobile:'.$data['device'], ['*'], now()->addDays(30))->plainTextToken
            : $user->createToken('spa', ['*'], now()->addHours(12))->plainTextToken;

        return ['token' => $token, 'user' => $this->profile_payload($user)];
    }

    private function ldapBind(string $username, string $password): bool
    {
        if (! function_exists('ldap_connect') || $password === '') {
            return false;
        }
        $conn = @ldap_connect((string) config('services.ldap.host'));
        if (! $conn) {
            return false;
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);

        return @ldap_bind($conn, config('services.ldap.domain').'\\'.$username, $password);
    }

    public function me(Request $request)
    {
        return $this->profile_payload($request->user());
    }

    public function logout(Request $request)
    {
        Audit::log('deconnexion', $request->user());
        $request->user()->currentAccessToken()?->delete();

        return response()->noContent();
    }

    public function profile(Request $request)
    {
        $u = $request->user();
        $data = $request->validate([
            'phone' => 'nullable|string|max:40',
            'delegate_id' => 'nullable|exists:users,id',
            'current_password' => 'nullable|string',
            'password' => 'nullable|string|min:10|confirmed',
        ]);
        if (! empty($data['password'])) {
            if (! $u->is_local || ! Hash::check((string) ($data['current_password'] ?? ''), (string) $u->password)) {
                throw ValidationException::withMessages(['current_password' => 'Mot de passe actuel incorrect.']);
            }
            $u->password = $data['password'];
        }
        $u->phone = $data['phone'] ?? $u->phone;
        if (array_key_exists('delegate_id', $data)) {
            $u->delegate_id = $data['delegate_id'];
        }
        $u->save();
        Audit::log('profil', $u);

        return $this->profile_payload($u);
    }

    private function profile_payload(User $u): array
    {
        $u->load('department', 'groups', 'manager', 'delegate');
        $shift = app(Notifier::class)->onCall();

        return [
            'id' => $u->id,
            'name' => $u->name,
            'username' => $u->username,
            'email' => $u->email,
            'phone' => $u->phone,
            'job_title' => $u->job_title,
            'department' => $u->department?->only('id', 'name', 'direction', 'site'),
            'manager' => $u->manager?->only('id', 'name'),
            'delegate' => $u->delegate?->only('id', 'name'),
            'is_local' => $u->is_local,
            'roles' => $u->roleCodes(),
            'role_labels' => array_values(array_intersect_key(Roles::LABELS, array_flip($u->roleCodes()))),
            'groups' => $u->groups->map->only('id', 'name', 'level'),
            'is_agent' => $u->isAgent(),
            'on_call' => [
                'phone' => $shift?->phone ?: Setting::get('on_call_phone'),
                'name' => $u->isAgent() ? $shift?->user?->name : null,
            ],
            'announcements' => Announcement::query()->where('active', true)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->get(['id', 'message', 'level', 'ticket_id']),
        ];
    }
}
