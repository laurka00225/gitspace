<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Notifications push vers l'application mobile (Firebase Cloud Messaging, API HTTP v1).
 * Actif seulement si le compte de service Firebase est déposé dans
 * storage/app/firebase/service-account.json (fichier secret, hors dépôt git).
 */
class PushService
{
    private function credentials(): ?array
    {
        $path = storage_path('app/firebase/service-account.json');
        if (! is_file($path)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($path), true);

        return isset($json['client_email'], $json['private_key'], $json['project_id']) ? $json : null;
    }

    public function enabled(): bool
    {
        return $this->credentials() !== null;
    }

    private function accessToken(array $c): ?string
    {
        return Cache::remember('fcm_access_token', 3000, function () use ($c) {
            $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
            $now = time();
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode([
                'iss' => $c['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            openssl_sign("$head.$claims", $sig, $c['private_key'], 'sha256WithRSAEncryption');
            $res = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => "$head.$claims.".$b64($sig),
            ]);

            return $res->json('access_token');
        });
    }

    /** Envoie une notification à tous les appareils des utilisateurs. */
    public function send(iterable $users, string $title, string $body, array $data = []): void
    {
        $c = $this->credentials();
        if (! $c) {
            return;
        }
        $ids = collect($users)->filter()->map(fn (User $u) => $u->id)->unique();
        $devices = Device::query()->whereIn('user_id', $ids)->whereNotNull('push_token')->get();
        if ($devices->isEmpty()) {
            return;
        }
        try {
            $token = $this->accessToken($c);
        } catch (\Throwable $e) {
            Log::warning('FCM : jeton indisponible — '.$e->getMessage());

            return;
        }
        foreach ($devices as $d) {
            try {
                $res = Http::withToken((string) $token)->timeout(8)->post("https://fcm.googleapis.com/v1/projects/{$c['project_id']}/messages:send", [
                    'message' => [
                        'token' => $d->push_token,
                        'notification' => ['title' => $title, 'body' => mb_strimwidth($body, 0, 180, '…')],
                        'data' => array_map('strval', $data),
                        'android' => ['priority' => ($data['level'] ?? '') === 'critical' ? 'high' : 'normal',
                            'notification' => ['channel_id' => 'syshelpdesk', 'sound' => 'default']],
                    ],
                ]);
                if (in_array($res->status(), [404, 400], true) && str_contains($res->body(), 'UNREGISTERED')) {
                    $d->delete(); // jeton expiré : appareil désinstallé
                }
            } catch (\Throwable $e) {
                Log::warning('FCM : envoi impossible — '.$e->getMessage());
            }
        }
    }
}
