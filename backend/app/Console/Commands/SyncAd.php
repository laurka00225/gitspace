<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Synchronisation de l'annuaire Active Directory (EF-130, EF-06) :
 * nom, courriel, téléphone, service, fonction et responsable hiérarchique.
 * Variables : LDAP_HOST, LDAP_DOMAIN, LDAP_BASE_DN, LDAP_BIND_USER, LDAP_BIND_PASSWORD.
 */
class SyncAd extends Command
{
    protected $signature = 'helpdesk:sync-ad';

    protected $description = 'Synchronise les utilisateurs depuis l\'Active Directory';

    public function handle(): int
    {
        if (! function_exists('ldap_connect') || ! config('services.ldap.enabled')) {
            $this->error('LDAP non disponible (extension php-ldap ou LDAP_ENABLED).');

            return self::FAILURE;
        }
        $conn = ldap_connect((string) config('services.ldap.host'));
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        if (! @ldap_bind($conn, env('LDAP_BIND_USER'), env('LDAP_BIND_PASSWORD'))) {
            $this->error('Connexion à l\'annuaire refusée.');

            return self::FAILURE;
        }
        $attrs = ['samaccountname', 'displayname', 'mail', 'telephonenumber', 'department', 'title', 'manager', 'distinguishedname', 'useraccountcontrol'];
        $res = ldap_search($conn, (string) env('LDAP_BASE_DN'), '(&(objectCategory=person)(objectClass=user)(mail=*))', $attrs);
        $entries = ldap_get_entries($conn, $res);
        $byDn = [];
        $n = 0;
        for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
            $e = $entries[$i];
            $get = fn ($k) => $e[$k][0] ?? null;
            $dept = $get('department') ? Department::firstOrCreate(['name' => $get('department')]) : null;
            $user = User::updateOrCreate(['username' => strtolower((string) $get('samaccountname'))], [
                'name' => $get('displayname') ?? $get('samaccountname'), 'email' => strtolower((string) $get('mail')), 'phone' => $get('telephonenumber'),
                'job_title' => $get('title'), 'department_id' => $dept?->id, 'is_local' => false,
                'active' => ! (((int) $get('useraccountcontrol')) & 2),
            ]);
            $byDn[strtolower((string) $get('distinguishedname'))] = [$user, strtolower((string) $get('manager'))];
            $n++;
        }
        foreach ($byDn as [$user, $managerDn]) {
            if ($managerDn && isset($byDn[$managerDn])) {
                $user->update(['manager_id' => $byDn[$managerDn][0]->id]);
            }
        }
        $this->info("$n comptes synchronisés.");

        return self::SUCCESS;
    }
}
