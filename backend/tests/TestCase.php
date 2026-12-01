<?php

namespace Tests;

use App\Models\Role;
use App\Models\SupportGroup;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected User $requester;
    protected User $manager;
    protected User $chef;
    protected User $n1;
    protected User $n2;
    protected User $resp;
    protected User $rssi;
    protected User $dsi;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceSeeder::class);
        $g = SupportGroup::query()->pluck('id', 'level');
        $this->resp = $this->user('resp', [Roles::RESPONSABLE], ['N2']);
        $this->chef = $this->user('chef', [Roles::VALIDEUR]);
        $this->requester = $this->user('demandeur', [], [], $this->chef);
        $this->n1 = $this->user('n1', [Roles::N1], ['N1']);
        $this->n2 = $this->user('n2', [Roles::N2, Roles::ASTREINTE], ['N2']);
        $this->rssi = $this->user('rssi', [Roles::RSSI]);
        $this->dsi = $this->user('dsi', [Roles::DSI]);
        $this->admin = $this->user('admin', [Roles::ADMIN]);
    }

    protected function user(string $username, array $roles = [], array $levels = [], ?User $manager = null): User
    {
        $u = User::create(['name' => ucfirst($username), 'username' => $username, 'email' => "$username@test.local", 'password' => 'secret-password',
            'manager_id' => $manager?->id, 'phone' => '0102030405']);
        $u->roles()->sync(Role::query()->whereIn('code', $roles)->pluck('id'));
        foreach ($levels as $level) {
            $u->groups()->syncWithoutDetaching(SupportGroup::query()->where('level', $level)->pluck('id'));
        }

        return $u;
    }

    protected function as(User $u): static
    {
        $u->flushRoleCache();
        Sanctum::actingAs($u);

        return $this;
    }
}
