<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Contrôle d'accès par profil (§2.2, ENF-02) et authentification (ENF-01). */
class AccessControlTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_authentification_obligatoire(): void
    {
        $this->getJson('/api/tickets')->assertUnauthorized();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_connexion_par_identifiant(): void
    {
        $this->postJson('/api/auth/login', ['login' => 'demandeur', 'password' => 'mauvais'])->assertUnprocessable();
        $res = $this->postJson('/api/auth/login', ['login' => 'demandeur', 'password' => 'secret-password'])->assertOk();
        $this->withToken($res->json('token'))->getJson('/api/auth/me')->assertOk()->assertJsonPath('username', 'demandeur')->assertJsonPath('roles', ['demandeur']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'connexion']);
    }

    public function test_compte_desactive_refuse(): void
    {
        $this->requester->update(['active' => false]);
        $this->postJson('/api/auth/login', ['login' => 'demandeur', 'password' => 'secret-password'])->assertUnprocessable();
    }

    public function test_le_demandeur_ne_voit_que_ses_tickets(): void
    {
        Carbon::setTestNow('2026-12-01 09:00');
        $other = $this->user('autre');
        $mine = $this->as($this->requester)->postJson('/api/tickets', ['title' => 'Mon souci', 'description' => 'x'])->assertCreated()->json('id');
        $theirs = $this->as($other)->postJson('/api/tickets', ['title' => 'Autre souci', 'description' => 'y'])->assertCreated()->json('id');

        $this->as($this->requester)->getJson('/api/tickets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine);
        $this->getJson("/api/tickets/$theirs")->assertForbidden();
        // Le demandeur ne qualifie pas et ne voit pas les notes internes
        $this->postJson("/api/tickets/$mine/actions/qualify", ['type' => 'incident', 'category_id' => Category::first()->id, 'impact' => 'D', 'gravity' => 4])->assertForbidden();
        $this->as($this->n1)->postJson("/api/tickets/$mine/actions/note", ['body' => 'Note interne secrète'])->assertOk();
        $events = $this->as($this->requester)->getJson("/api/tickets/$mine")->json('events');
        $this->assertFalse(collect($events)->contains(fn ($e) => $e['body'] === 'Note interne secrète'));
        // Un demandeur ne crée pas pour un tiers
        $this->postJson('/api/tickets', ['title' => 't', 'description' => 'd', 'requester_id' => $other->id])->assertForbidden();
    }

    public function test_le_n1_voit_tout_et_enregistre_pour_un_tiers(): void
    {
        Carbon::setTestNow('2026-12-01 09:00');
        $this->as($this->requester)->postJson('/api/tickets', ['title' => 'A', 'description' => 'x'])->assertCreated();
        $this->as($this->n1)->postJson('/api/tickets', ['title' => 'B', 'description' => 'y', 'requester_id' => $this->requester->id, 'channel' => 'telephone'])
            ->assertCreated()->assertJsonPath('channel', 'telephone')->assertJsonPath('requester.id', $this->requester->id);
        $this->getJson('/api/tickets')->assertOk()->assertJsonCount(2, 'data');
        $this->assertMatchesRegularExpression('/^SYS-2026-\d{6}$/', Ticket::first()->number);
    }

    public function test_dsi_lecture_seule_et_administration_reservee(): void
    {
        $this->as($this->dsi)->postJson('/api/tickets', ['title' => 'x', 'description' => 'y'])->assertForbidden();
        $this->getJson('/api/kpi/monthly')->assertOk();
        $this->getJson('/api/admin/users')->assertForbidden();
        $this->as($this->requester)->getJson('/api/kpi/monthly')->assertForbidden();
        $this->getJson('/api/admin/resource/categories')->assertForbidden();
        $this->as($this->resp)->putJson('/api/admin/matrix', [])->assertForbidden();
        $this->getJson('/api/admin/settings')->assertOk();
        $this->as($this->admin)->getJson('/api/admin/users')->assertOk();
    }

    public function test_parametrage_trace_dans_l_audit(): void
    {
        $this->as($this->admin)->putJson('/api/admin/settings', ['settings' => ['escalation_threshold' => '80']])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'parametre_modifie', 'user_id' => $this->admin->id]);
        $this->assertSame('80', \App\Models\Setting::get('escalation_threshold'));
    }

    public function test_reouverture_sous_5_jours_comptee(): void
    {
        Carbon::setTestNow('2026-12-01 09:00');
        $id = $this->as($this->n1)->postJson('/api/tickets', ['title' => 'x', 'description' => 'y', 'requester_id' => $this->requester->id, 'type' => 'incident',
            'category_id' => Category::query()->where('code', 'poste')->value('id'), 'impact' => 'D', 'gravity' => 4])->json('id');
        $this->postJson("/api/tickets/$id/actions/take_charge")->assertOk();
        $this->postJson("/api/tickets/$id/actions/resolve", ['cause' => 'c', 'solution' => 's'])->assertOk();
        $this->as($this->requester)->postJson("/api/tickets/$id/actions/accept")->assertOk()->assertJsonPath('status', 'clos');
        Carbon::setTestNow('2026-12-03 09:00');
        $this->postJson("/api/tickets/$id/actions/reopen", ['comment' => 'Le problème revient'])->assertOk()->assertJsonPath('status', 'en_cours');
        $this->assertTrue(Ticket::find($id)->reopened_within_5_days);
    }

    public function test_resolution_exige_cause_et_solution_et_escalade_un_diagnostic(): void
    {
        Carbon::setTestNow('2026-12-01 09:00');
        $id = $this->as($this->n1)->postJson('/api/tickets', ['title' => 'x', 'description' => 'y', 'requester_id' => $this->requester->id, 'type' => 'incident',
            'category_id' => Category::query()->where('code', 'serveur')->value('id'), 'impact' => 'C', 'gravity' => 3])->json('id');
        $this->postJson("/api/tickets/$id/actions/take_charge")->assertOk();
        $this->postJson("/api/tickets/$id/actions/resolve", ['solution' => 's'])->assertUnprocessable();
        $this->postJson("/api/tickets/$id/actions/escalate", ['level' => 'N2'])->assertUnprocessable();
        $this->postJson("/api/tickets/$id/actions/escalate", ['level' => 'N2', 'diagnosis' => 'Redémarrage sans effet'])->assertOk()->assertJsonPath('level', 'N2');
    }
}
