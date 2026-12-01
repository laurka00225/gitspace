<?php

namespace Tests\Feature;

use App\Models\CannedResponse;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Fonctions v2 : affectation automatique, abonnés, mentions, étiquettes, fusion, actions groupées, réponses types, appareils. */
class WorkspaceTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function incident(array $extra = []): Ticket
    {
        Carbon::setTestNow('2026-12-01 09:00');
        $id = $this->as($this->n1)->postJson('/api/tickets', $extra + [
            'title' => 'Serveur lent', 'description' => 'x', 'requester_id' => $this->requester->id, 'type' => 'incident',
            'category_id' => Category::query()->where('code', 'serveur')->value('id'), 'impact' => 'C', 'gravity' => 3,
        ])->assertCreated()->json('id');

        return Ticket::findOrFail($id);
    }

    public function test_affectation_automatique_au_moins_charge(): void
    {
        $other = $this->user('n2bis', [\App\Support\Roles::N2], ['N2']);
        $t1 = $this->incident();
        $first = $t1->assignee_id;
        $this->assertContains($first, [$this->n2->id, $other->id, $this->resp->id]);
        $t2 = $this->incident();
        $this->assertNotSame($first, $t2->assignee_id, 'Le second ticket va à un autre membre du groupe');

        Setting::put('auto_assign', '0');
        $this->assertNull($this->incident()->assignee_id);
    }

    public function test_abonnes_et_mentions(): void
    {
        $t = $this->incident();
        $colleague = $this->user('collegue');
        $this->as($this->requester)->postJson("/api/tickets/{$t->id}/actions/add_watcher", ['user_id' => $colleague->id])->assertOk();
        $this->as($colleague)->getJson("/api/tickets/{$t->id}")->assertOk()->assertJsonPath('watchers.0.name', 'Collegue');

        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/reply", ['body' => 'Redémarrage du service en cours'])->assertOk();
        $this->assertTrue($colleague->notifications()->exists(), 'Les abonnés sont informés');

        $this->as($this->n1)->postJson("/api/tickets/{$t->id}/actions/note", ['body' => 'Peux-tu regarder @resp ?'])->assertOk();
        $this->assertTrue($this->resp->notifications()->get()->contains(fn ($n) => str_contains($n->data['title'], 'mentionné')));

        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/actions/follow", ['on' => true])->assertOk()->assertJsonPath('following', true);
    }

    public function test_etiquettes_fusion_et_actions_groupees(): void
    {
        $a = $this->incident();
        $b = $this->incident(['title' => 'Serveur lent (doublon)']);
        $this->as($this->n1)->postJson("/api/tickets/{$a->id}/actions/tags", ['tags' => ['Lenteur', 'srv-fic01']])->assertOk()->assertJsonPath('tags', ['lenteur', 'srv-fic01']);
        $this->getJson('/api/tickets?tag=lenteur')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson("/api/tickets/{$b->id}/actions/merge", ['target' => $a->number])->assertOk()->assertJsonPath('id', $a->id);
        $b->refresh();
        $this->assertSame('annule', $b->status);
        $this->assertSame($a->id, $b->merged_into_id);
        $this->assertTrue($a->watchers()->where('users.id', $this->requester->id)->exists());

        $c = $this->incident();
        $this->as($this->n2)->postJson('/api/tickets-bulk', ['ids' => [$a->id, $c->id], 'action' => 'tags', 'tags' => ['urgent']])->assertOk()->assertJsonPath('done', 2);
        $this->as($this->requester)->postJson('/api/tickets-bulk', ['ids' => [$a->id], 'action' => 'assign', 'assignee_id' => $this->n2->id])
            ->assertOk()->assertJsonPath('done', 0);
    }

    public function test_reponses_types_et_recherche(): void
    {
        $this->as($this->requester)->getJson('/api/canned')->assertForbidden();
        $this->as($this->n1)->getJson('/api/canned')->assertOk()->assertJsonFragment(['title' => 'Redémarrage du poste']);
        $id = $this->postJson('/api/canned', ['title' => 'Ma réponse', 'body' => 'Bonjour {{demandeur}}', 'shared' => false])->assertCreated()->json('id');
        $this->as($this->n2)->getJson('/api/canned')->assertJsonMissing(['title' => 'Ma réponse']);
        $this->as($this->n2)->deleteJson("/api/canned/$id")->assertForbidden();
        $this->assertSame(1, CannedResponse::query()->whereKey($id)->count());

        $t = $this->incident();
        $this->as($this->requester)->getJson('/api/search?q='.$t->number)->assertOk()->assertJsonPath('tickets.0.id', $t->id);
        $this->as($this->user('etranger'))->getJson('/api/search?q='.$t->number)->assertOk()->assertJsonCount(0, 'tickets');
    }

    public function test_appareil_mobile_et_jeton_longue_duree(): void
    {
        $res = $this->postJson('/api/auth/login', ['login' => 'demandeur', 'password' => 'secret-password', 'device' => 'Pixel 8'])->assertOk();
        $this->withToken($res->json('token'))->postJson('/api/devices', ['push_token' => 'abc', 'platform' => 'android'])->assertOk()->assertJsonPath('push_enabled', false);
        $this->assertDatabaseHas('devices', ['user_id' => $this->requester->id, 'push_token' => 'abc']);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'mobile:Pixel 8']);
    }

    public function test_presence_sur_un_ticket(): void
    {
        $t = $this->incident();
        $this->as($this->n1)->postJson("/api/tickets/{$t->id}/presence")->assertOk();
        $this->as($this->n2)->postJson("/api/tickets/{$t->id}/presence", ['typing' => true])->assertOk()->assertJsonPath('viewers.0.name', 'N1');
        $this->as($this->user('autre'))->postJson("/api/tickets/{$t->id}/presence")->assertForbidden();
    }
}
