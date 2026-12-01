<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\OnCallShift;
use App\Models\Survey;
use App\Models\Ticket;
use App\Services\KpiService;
use App\Services\SlaMonitor;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Scénarios de recette bloquants du cahier des charges (§10.3).
 */
class RecetteTest extends TestCase
{
    private function cat(string $code): int
    {
        return Category::query()->where('code', $code)->value('id');
    }

    private function incident(array $extra = [], ?string $at = null): Ticket
    {
        if ($at) {
            Carbon::setTestNow($at);
        }
        $res = $this->as($this->n1)->postJson('/api/tickets', $extra + [
            'title' => 'Incident de test', 'description' => 'Description', 'requester_id' => $this->requester->id,
            'channel' => 'telephone', 'type' => 'incident', 'category_id' => $this->cat('serveur'), 'impact' => 'C', 'gravity' => 3,
        ])->assertCreated();

        return Ticket::findOrFail($res->json('id'));
    }

    private function notified($user, string $needle): bool
    {
        return $user->notifications()->get()->contains(fn ($n) => str_contains($n->data['title'].' '.$n->data['message'], $needle));
    }

    private function tick(string $at): void
    {
        Carbon::setTestNow($at);
        app(SlaMonitor::class)->run();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Scénario 1 : A × 1 → P1, alertes Responsable, DSI à 30 min, DG à 2 h, astreinte hors heures ouvrées. */
    public function test_1_p1_et_escalades_hierarchiques(): void
    {
        OnCallShift::create(['user_id' => $this->n2->id, 'starts_at' => '2026-12-01 17:30', 'ends_at' => '2026-12-02 07:30', 'phone' => '0700000000']);
        $t = $this->incident(['impact' => 'A', 'gravity' => 1], '2026-12-01 20:00');

        $this->assertSame('P1', $t->priority);
        $this->assertSame('24x7', $t->sla_calendar);
        $this->assertSame('2026-12-01 20:15', $t->ack_due_at->format('Y-m-d H:i'));
        $this->assertSame('2026-12-02 00:00', $t->resolution_due_at->format('Y-m-d H:i'));
        $this->assertTrue($this->notified($this->resp, 'P1'), 'Responsable Système alerté immédiatement');
        $this->assertTrue($this->notified($this->n2, 'Astreinte'), 'Technicien d\'astreinte alerté hors heures ouvrées');
        $this->assertDatabaseHas('outgoing_messages', ['channel' => 'sms', 'recipient' => '0700000000']);

        $this->tick('2026-12-01 20:20');
        $this->assertFalse($this->notified($this->dsi, 'Escalade'));
        $this->tick('2026-12-01 20:31');
        $this->assertTrue($this->notified($this->dsi, 'Escalade'), 'DSI alertée à 30 min');
        $this->assertDatabaseHas('escalations', ['ticket_id' => $t->id, 'to' => 'DSI', 'trigger' => '30_min']);
        $this->tick('2026-12-01 22:01');
        $this->assertDatabaseHas('escalations', ['ticket_id' => $t->id, 'to' => 'Direction générale']);
    }

    /** Scénario 2 : P3 créé un vendredi à 16 h 30 → prise en compte lundi 8 h 30. */
    public function test_2_echeance_en_heures_ouvrees(): void
    {
        $t = $this->incident(['impact' => 'D', 'gravity' => 1], '2026-11-27 16:30');
        $this->assertSame('P3', $t->priority);
        $this->assertSame('2026-11-30 08:30', $t->ack_due_at->format('Y-m-d H:i'));
    }

    /** Scénario 3 : 3 h ouvrées en attente demandeur décalent les échéances de 3 h ouvrées. */
    public function test_3_suspension_decale_les_echeances(): void
    {
        $t = $this->incident([], '2026-12-01 08:00'); // P3 : résolution 3 jours ouvrés → 04/12 08:00
        $this->assertSame('2026-12-04 08:00', $t->resolution_due_at->format('Y-m-d H:i'));
        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/take_charge")->assertOk();
        $this->postJson("/api/tickets/{$t->id}/actions/start")->assertOk();
        Carbon::setTestNow('2026-12-01 09:00');
        $this->postJson("/api/tickets/{$t->id}/actions/suspend", ['type' => 'demandeur', 'reason' => 'Info manquante', 'question' => 'Quel poste ?'])->assertOk();

        Carbon::setTestNow('2026-12-01 12:00');
        $this->as($this->requester)->postJson("/api/tickets/{$t->id}/actions/comment", ['body' => 'Le poste PC-123'])->assertOk();
        $t->refresh();
        $this->assertSame('en_cours', $t->status, 'La réponse du demandeur reprend le traitement');
        $this->assertSame(180, $t->suspended_minutes);
        $this->assertSame('2026-12-04 11:00', $t->resolution_due_at->format('Y-m-d H:i'));

        Carbon::setTestNow('2026-12-02 10:00');
        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/resolve", ['cause' => 'Pilote', 'solution' => 'Mise à jour du pilote'])->assertOk();
        $t->refresh();
        $this->assertSame(720 - 180, $t->effective_minutes, 'Durée effective hors suspension');
        $this->assertTrue($t->resolution_met);
    }

    /** Scénario 4 : escalade à 75 % du délai de résolution. */
    public function test_4_escalade_a_75_pourcent(): void
    {
        $t = $this->incident(['impact' => 'B', 'gravity' => 2], '2026-12-01 08:00'); // P2 : 8 h ouvrées
        $this->assertSame('P2', $t->priority);
        $this->tick('2026-12-01 13:30'); // 330 min = 68 %
        $this->assertDatabaseMissing('escalations', ['ticket_id' => $t->id, 'trigger' => 'seuil_75']);
        $this->tick('2026-12-01 14:01'); // 361 min ≥ 75 %
        $this->assertDatabaseHas('escalations', ['ticket_id' => $t->id, 'trigger' => 'seuil_75', 'type' => 'fonctionnelle']);
        $this->assertTrue($this->notified($this->resp, '75'));
        $this->assertDatabaseHas('escalations', ['ticket_id' => $t->id, 'trigger' => '1_h', 'to' => 'Responsable Système']);
    }

    /** Scénario 5 : droits d'accès réalisables après approbation du propriétaire ; délai depuis l'approbation. */
    public function test_5_validation_prealable_du_proprietaire(): void
    {
        $owner = $this->user('proprietaire');
        $item = CatalogItem::query()->where('code', 'droits')->first();
        Carbon::setTestNow('2026-12-01 08:00');
        $id = $this->as($this->requester)->postJson('/api/tickets', ['title' => 'Accès au partage', 'description' => 'Merci', 'catalog_item_id' => $item->id,
            'form_data' => ['ressource' => '\\\\srv\\compta', 'proprietaire_id' => $owner->id, 'type_acces' => 'Lecture']])->assertCreated()->json('id');
        $this->as($this->n1)->postJson("/api/tickets/$id/actions/qualify", ['type' => 'demande', 'category_id' => $item->category_id, 'catalog_item_id' => $item->id])->assertOk()
            ->assertJsonPath('status', 'attente_validation');
        $t = Ticket::find($id);
        $this->assertNull($t->resolution_due_at, 'Le délai de réalisation n\'a pas démarré');
        $this->as($this->n2)->postJson("/api/tickets/$id/actions/take_charge")->assertForbidden();
        $this->as($this->n1)->postJson("/api/tickets/$id/actions/approve", ['approve' => true])->assertForbidden();

        Carbon::setTestNow('2026-12-02 10:00');
        $this->as($owner)->getJson("/api/tickets/$id")->assertOk()->assertJsonFragment(['abilities' => ['approve']]);
        $this->postJson("/api/tickets/$id/actions/approve", ['approve' => true])->assertOk()->assertJsonPath('status', 'qualifie');
        $t->refresh();
        $this->assertSame('2026-12-04 10:00', $t->resolution_due_at->format('Y-m-d H:i'), '2 jours ouvrés depuis l\'approbation');
        $this->as($this->n2)->postJson("/api/tickets/$id/actions/take_charge")->assertOk();
    }

    /** Scénario 6 : 3 relances puis clôture au bout de 5 jours ouvrés. */
    public function test_6_relances_et_cloture_sans_reponse(): void
    {
        $t = $this->incident([], '2026-12-01 08:00');
        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/take_charge")->assertOk();
        $this->postJson("/api/tickets/{$t->id}/actions/suspend", ['type' => 'demandeur', 'reason' => 'Information manquante'])->assertOk();

        foreach (['2026-12-02 08:01' => 1, '2026-12-03 08:01' => 2, '2026-12-04 08:01' => 3, '2026-12-07 08:01' => 3] as $at => $count) {
            $this->tick($at);
            $this->assertSame($count, $t->fresh()->requester_reminders, $at);
        }
        $this->assertSame('attente_demandeur', $t->fresh()->status);
        $this->tick('2026-12-08 08:01'); // 5 jours ouvrés
        $t->refresh();
        $this->assertSame('clos', $t->status);
        $this->assertSame('Sans réponse du demandeur', $t->closure_reason);
    }

    /** Scénario 7 : clôture automatique 2 jours ouvrés après la résolution. */
    public function test_7_cloture_tacite(): void
    {
        $t = $this->incident([], '2026-12-04 10:00'); // vendredi
        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/take_charge")->assertOk();
        $this->postJson("/api/tickets/{$t->id}/actions/resolve", ['cause' => 'x', 'solution' => 'y'])->assertOk();
        $this->tick('2026-12-08 09:59');
        $this->assertSame('resolu', $t->fresh()->status);
        $this->tick('2026-12-08 10:00');
        $this->assertSame('clos', $t->fresh()->status);
        $this->assertTrue(Survey::query()->where('ticket_id', $t->id)->exists(), 'Enquête de satisfaction envoyée');
    }

    /** Scénario 8 : sécurité → gravité ≥ Élevé, Critique si propagation ; RSSI notifié. */
    public function test_8_incident_de_securite(): void
    {
        $t = $this->incident(['category_id' => $this->cat('securite'), 'impact' => 'D', 'gravity' => 4], '2026-12-01 09:00');
        $this->assertSame(2, $t->gravity);
        $this->assertSame('P3', $t->priority);
        $this->assertTrue($this->notified($this->rssi, 'sécurité'));

        $t2 = $this->incident(['category_id' => $this->cat('securite'), 'impact' => 'C', 'gravity' => 4, 'security_spread' => true]);
        $this->assertSame(1, $t2->gravity);
        $this->assertSame('P2', $t2->priority);

        // Cloisonnement (EF-92) : un autre demandeur et un N1 non affecté ne voient pas le ticket
        $other = $this->user('autre');
        $this->as($other)->getJson("/api/tickets/{$t->id}")->assertForbidden();
        $n1b = $this->user('n1b', [\App\Support\Roles::N1]);
        $this->as($n1b)->getJson("/api/tickets/{$t->id}")->assertForbidden();
        $this->as($this->rssi)->getJson("/api/tickets/{$t->id}")->assertOk()->assertJsonFragment(['security']);
    }

    /** Scénario 9 : seul le Responsable Système abaisse un P1. */
    public function test_9_abaissement_du_p1(): void
    {
        $t = $this->incident(['impact' => 'A', 'gravity' => 1], '2026-12-01 09:00');
        $payload = ['impact' => 'C', 'gravity' => 3, 'justification' => 'Impact surestimé'];
        $this->as($this->n1)->postJson("/api/tickets/{$t->id}/actions/prioritize", $payload)->assertForbidden();
        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/prioritize", $payload)->assertForbidden();
        $this->assertSame('P1', $t->fresh()->priority);
        $this->as($this->resp)->postJson("/api/tickets/{$t->id}/actions/prioritize", $payload)->assertOk()->assertJsonPath('priority', 'P3');
        $this->assertDatabaseHas('ticket_events', ['ticket_id' => $t->id, 'field' => 'priorité', 'old_value' => 'P1', 'new_value' => 'P3', 'body' => 'Impact surestimé']);
    }

    /** Scénario 10 : indicateurs du rapport mensuel = recalcul manuel. */
    public function test_10_indicateurs_mensuels(): void
    {
        // 4 incidents P3 en décembre : 3 résolus dans les délais, 1 en retard ; 1 résolu par le N1
        $ids = [];
        foreach (['2026-12-01 08:00', '2026-12-02 08:00', '2026-12-03 08:00', '2026-12-07 08:00'] as $i => $at) {
            $t = $this->incident([], $at);
            $tech = $i === 0 ? $this->n1 : $this->n2;
            Carbon::setTestNow(Carbon::parse($at)->addMinutes(30));
            $this->as($tech)->postJson("/api/tickets/{$t->id}/actions/take_charge")->assertOk();
            Carbon::setTestNow($i === 3 ? '2026-12-14 08:00' : Carbon::parse($at)->addDay());
            $this->postJson("/api/tickets/{$t->id}/actions/resolve", ['cause' => 'c', 'solution' => 's'])->assertOk();
            $this->as($this->requester)->postJson("/api/tickets/{$t->id}/actions/accept")->assertOk();
            $this->postJson("/api/tickets/{$t->id}/survey", ['rating' => [5, 4, 3, 4][$i]])->assertOk();
            $ids[] = $t->id;
        }
        Carbon::setTestNow('2026-12-20 10:00');
        $k = app(KpiService::class)->month(2026, 12);
        $this->assertSame(4, $k['global']['received']);
        $this->assertSame(100.0, $k['global']['ack_rate']);
        $this->assertSame(75.0, $k['global']['resolution_rate']);
        $this->assertSame(25.0, $k['global']['n1_rate']);
        $this->assertSame(0.0, $k['global']['reopen_rate']);
        $this->assertSame(4.0, $k['global']['satisfaction']);
        $p3 = collect($k['by_priority'])->firstWhere('priority', 'P3');
        $this->assertSame(75.0, $p3['resolution_rate']);
        $this->assertFalse($p3['objective_90_met']);
        $this->as($this->dsi)->getJson('/api/kpi/monthly?year=2026&month=12')->assertOk()->assertJsonPath('global.received', 4);
    }
}
