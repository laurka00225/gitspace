<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KbArticle;
use App\Models\Ticket;
use App\Services\TicketWorkflow;
use App\Support\Roles;
use Illuminate\Http\Request;

/** Base de connaissances (EF-65, EF-74, EF-100 à EF-103). */
class KbController extends Controller
{
    private function visible(Request $r)
    {
        $q = KbArticle::query()->with('category:id,name', 'author:id,name')->withCount('tickets');
        if (! $r->user()->isAgent()) {
            $q->where('status', 'publie')->where('visibility', 'publique');
        }

        return $q;
    }

    public function index(Request $r)
    {
        $q = $this->visible($r);
        if ($r->filled('q')) {
            foreach (array_filter(preg_split('/\s+/', $r->input('q'))) as $w) {
                $s = '%'.$w.'%';
                $q->where(fn ($x) => $x->where('title', 'like', $s)->orWhere('keywords', 'like', $s)->orWhere('symptoms', 'like', $s)->orWhere('solution', 'like', $s));
            }
        }
        foreach (['category_id', 'status', 'visibility'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, $r->input($f));
            }
        }

        return $q->orderByRaw("status = 'publie' desc")->orderByDesc('tickets_count')->orderByDesc('updated_at')->limit(100)->get();
    }

    public function show(Request $r, KbArticle $article)
    {
        abort_unless($r->user()->isAgent() || ($article->status === 'publie' && $article->visibility === 'publique'), 403);
        $article->increment('views');

        return $article->load('category:id,name', 'author:id,name', 'publisher:id,name', 'attachments')->loadCount('tickets');
    }

    private function rules(): array
    {
        return [
            'title' => 'required|string|max:200', 'category_id' => 'nullable|exists:categories,id', 'symptoms' => 'nullable|string',
            'cause' => 'nullable|string', 'solution' => 'required|string', 'procedure' => 'nullable|string', 'keywords' => 'nullable|string|max:250',
            'visibility' => 'required|in:interne,publique', 'source_ticket_id' => 'nullable|exists:tickets,id',
        ];
    }

    public function store(Request $r)
    {
        $a = KbArticle::create($r->validate($this->rules()) + ['author_id' => $r->user()->id, 'status' => 'brouillon']);
        if ($a->source_ticket_id) {
            $t = Ticket::find($a->source_ticket_id);
            $a->tickets()->syncWithoutDetaching([$t->id]);
            app(TicketWorkflow::class)->event($t, 'lien', ['body' => 'Article de connaissance créé : '.$a->title], $r->user());
        }

        return response()->json($a, 201);
    }

    public function update(Request $r, KbArticle $article)
    {
        // N1 : propose (brouillons) ; N2 / Responsable : rédigent et publient (§2.2)
        abort_if($article->status === 'publie' && ! $r->user()->hasRole(Roles::N2, Roles::RESPONSABLE, Roles::ASTREINTE), 403, 'Seul un N2 ou le Responsable Système modifie un article publié.');
        $article->update($r->validate($this->rules() + ['status' => 'nullable|in:brouillon,publie,archive', 'reviewed_at' => 'nullable|date']));

        return $article;
    }

    public function publish(Request $r, KbArticle $article)
    {
        abort_unless($r->user()->hasRole(Roles::N2, Roles::RESPONSABLE, Roles::ASTREINTE), 403, 'Publication réservée aux N2 et au Responsable Système (EF-101).');
        $article->update(['status' => 'publie', 'published_by' => $r->user()->id, 'published_at' => now(), 'reviewed_at' => now()]);

        return $article;
    }

    public function link(Request $r, KbArticle $article, Ticket $ticket)
    {
        abort_unless($ticket->isVisibleTo($r->user()), 403);
        $article->tickets()->syncWithoutDetaching([$ticket->id]);

        return response()->noContent();
    }
}
