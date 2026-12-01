import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { UI } from '../../shared/ui';

/** Base de connaissances : liste et recherche (EF-100, EF-102). */
@Component({
  selector: 'app-kb-list',
  imports: [RouterLink, FormsModule, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head">
      <div><h1>Base de connaissances</h1><div class="sub">{{ auth.isAgent() ? 'Solutions documentées par le Service Système' : 'Trouvez une solution avant de faire une saisine' }}</div></div>
      @if (auth.isAgent()) { <a class="btn primary" routerLink="/connaissances/nouveau"><app-icon name="plus" />Nouvel article</a> }
    </div>
    <div class="card search-card">
      <app-icon name="search" [size]="20" />
      <input class="big" placeholder="Décrivez votre problème : mot de passe, imprimante, messagerie…" [(ngModel)]="q" (keyup.enter)="load()" />
      <select class="input" [(ngModel)]="category" (change)="load()"><option value="">Toutes catégories</option>@for (c of lk.data()?.categories; track c.id) { <option [value]="c.id">{{ c.name }}</option> }</select>
      @if (auth.isAgent()) { <select class="input" [(ngModel)]="status" (change)="load()"><option value="">Tous statuts</option><option value="publie">Publiés</option><option value="brouillon">Brouillons</option><option value="archive">Archivés</option></select> }
      <button class="btn primary" (click)="load()">Rechercher</button>
    </div>
    <div class="grid cols-3 mt">
      @for (a of items(); track a.id) {
        <a class="card art" [routerLink]="['/connaissances', a.id]">
          <div class="row"><span class="badge">{{ a.category?.name ?? 'Général' }}</span>
            @if (auth.isAgent()) {
              <span class="badge {{ a.status === 'publie' ? 'ok' : a.status === 'brouillon' ? 'warn' : '' }}">{{ a.status === 'publie' ? 'Publié' : a.status === 'brouillon' ? 'Brouillon' : 'Archivé' }}</span>
              <span class="badge {{ a.visibility === 'publique' ? 'info' : '' }}">{{ a.visibility === 'publique' ? 'Public' : 'Interne' }}</span>
            }</div>
          <h3>{{ a.title }}</h3>
          <p class="muted clamp">{{ a.symptoms || a.solution }}</p>
          <span class="faint">{{ a.tickets_count }} ticket(s) lié(s) · {{ a.views }} consultation(s)</span>
        </a>
      } @empty { <div class="card" style="grid-column:1/-1"><app-empty icon="book" text="Aucun article ne correspond." /></div> }
    </div>
  </div>`,
  styles: [`.search-card{display:flex;align-items:center;gap:12px;padding:12px 16px;flex-wrap:wrap;color:var(--text-3)}.big{flex:1;min-width:240px;border:0;font:inherit;font-size:16px;outline:none;color:var(--text)}.search-card select{width:auto}
    .art{padding:18px;display:flex;flex-direction:column;gap:8px;color:var(--text);text-decoration:none!important;transition:transform .12s,box-shadow .12s}.art:hover{transform:translateY(-2px);box-shadow:var(--shadow-lg)}
    .clamp{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;margin:0}`],
})
export class KbListComponent implements OnInit {
  private api = inject(ApiService);
  auth = inject(AuthService);
  lk = inject(LookupService);
  readonly items = signal<any[]>([]);
  q = '';
  category = '';
  status = '';
  ngOnInit(): void { this.lk.load(); this.load(); }
  async load(): Promise<void> { this.items.set(await this.api.get('/kb', { q: this.q, category_id: this.category, status: this.status })); }
}

/** Consultation d'un article. */
@Component({
  selector: 'app-kb-view',
  imports: [RouterLink, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  @if (a(); as a) {
  <div class="page narrow">
    <a routerLink="/connaissances" class="back"><app-icon name="arrowLeft" [size]="16" />Base de connaissances</a>
    <div class="card art">
      <div class="row between">
        <div class="row"><span class="badge">{{ a.category?.name ?? 'Général' }}</span>
          @if (auth.isAgent()) { <span class="badge {{ a.status === 'publie' ? 'ok' : 'warn' }}">{{ a.status }}</span><span class="badge">{{ a.visibility }}</span> }</div>
        @if (auth.isAgent()) {
          <div class="row">
            @if (a.status !== 'publie' && canPublish()) { <button class="btn success sm" (click)="publish()"><app-icon name="check" [size]="15" />Publier</button> }
            <a class="btn sm" [routerLink]="['/connaissances', a.id, 'modifier']"><app-icon name="edit" [size]="15" />Modifier</a>
          </div>
        }
      </div>
      <h1>{{ a.title }}</h1>
      <div class="faint">Par {{ a.author?.name ?? '—' }} · revu le {{ a.reviewed_at ? (a.reviewed_at | date: 'dd/MM/yyyy') : '—' }} · {{ a.tickets_count }} ticket(s) lié(s)</div>
      @if (a.symptoms) { <section><h3>Symptômes</h3><p class="pre">{{ a.symptoms }}</p></section> }
      @if (a.cause) { <section><h3>Cause</h3><p class="pre">{{ a.cause }}</p></section> }
      <section class="sol"><h3><app-icon name="checkCircle" />Solution</h3><p class="pre">{{ a.solution }}</p></section>
      @if (a.procedure) { <section><h3>Procédure</h3><p class="pre">{{ a.procedure }}</p></section> }
      @if (!auth.isAgent()) {
        <div class="alert info"><app-icon name="info" [size]="16" /><div>Cela n'a pas suffi ? <a routerLink="/tickets/nouveau">Faites une saisine</a>, le Service Système prendra le relais.</div></div>
      }
    </div>
  </div>
  }`,
  styles: [`.narrow{max-width:900px}.back{display:inline-flex;gap:6px;align-items:center;color:var(--text-2);margin-bottom:12px}.art{padding:26px 30px;display:flex;flex-direction:column;gap:14px}
    section h3{margin-bottom:6px;display:flex;gap:8px;align-items:center}.sol{background:var(--ok-50);border:1px solid #b4e2c8;border-radius:12px;padding:14px 16px}.sol h3{color:var(--ok)}`],
})
export class KbViewComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private toast = inject(ToastService);
  auth = inject(AuthService);
  readonly a = signal<any>(null);
  readonly canPublish = computed(() => this.auth.hasRole('technicien_n2', 'responsable_systeme', 'astreinte'));
  async ngOnInit(): Promise<void> { this.a.set(await this.api.get(`/kb/${this.route.snapshot.paramMap.get('id')}`)); }
  async publish(): Promise<void> {
    try { this.a.set({ ...this.a(), ...(await this.api.post(`/kb/${this.a().id}/publish`)) }); this.toast.show('Article publié.'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
}

/** Rédaction d'un article (EF-101 : brouillon puis publication par un N2 ou le Responsable). */
@Component({
  selector: 'app-kb-edit',
  imports: [RouterLink, FormsModule, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page narrow">
    <div class="page-head"><h1>{{ id ? 'Modifier l\\'article' : 'Nouvel article' }}</h1></div>
    <div class="card card-body form-grid">
      <div class="field full"><label class="req">Titre</label><input class="input" [(ngModel)]="m.title" /></div>
      <div class="field"><label>Catégorie</label><select class="input" [(ngModel)]="m.category_id"><option [ngValue]="null">—</option>@for (c of lk.data()?.categories; track c.id) { <option [ngValue]="c.id">{{ c.name }}</option> }</select></div>
      <div class="field"><label>Visibilité</label><select class="input" [(ngModel)]="m.visibility"><option value="interne">Interne (agents)</option><option value="publique">Publique (portail des demandeurs)</option></select></div>
      <div class="field full"><label>Symptômes</label><textarea class="input" rows="3" [(ngModel)]="m.symptoms"></textarea></div>
      <div class="field full"><label>Cause</label><textarea class="input" rows="2" [(ngModel)]="m.cause"></textarea></div>
      <div class="field full"><label class="req">Solution</label><textarea class="input" rows="5" [(ngModel)]="m.solution"></textarea></div>
      <div class="field full"><label>Procédure détaillée</label><textarea class="input" rows="5" [(ngModel)]="m.procedure"></textarea></div>
      <div class="field"><label>Mots-clés</label><input class="input" [(ngModel)]="m.keywords" /></div>
      @if (id) { <div class="field"><label>Statut</label><select class="input" [(ngModel)]="m.status"><option value="brouillon">Brouillon</option><option value="archive">Archivé</option>@if (m.status === 'publie') { <option value="publie">Publié</option> }</select></div> }
    </div>
    <div class="row mt" style="justify-content:flex-end">
      <a class="btn" [routerLink]="id ? ['/connaissances', id] : '/connaissances'">Annuler</a>
      <button class="btn primary" [disabled]="!m.title || !m.solution" (click)="save()">Enregistrer</button>
    </div>
  </div>`,
  styles: ['.narrow{max-width:900px}'],
})
export class KbEditComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private toast = inject(ToastService);
  lk = inject(LookupService);
  private cdr = inject(ChangeDetectorRef);
  id: number | null = null;
  m: any = { title: '', category_id: null, visibility: 'interne', symptoms: '', cause: '', solution: '', procedure: '', keywords: '' };

  async ngOnInit(): Promise<void> {
    this.lk.load();
    this.id = Number(this.route.snapshot.paramMap.get('id')) || null;
    if (this.id) { this.m = await this.api.get(`/kb/${this.id}`); this.cdr.markForCheck(); }
  }
  async save(): Promise<void> {
    try {
      const a = this.id ? await this.api.put(`/kb/${this.id}`, this.m) : await this.api.post('/kb', this.m);
      this.toast.show('Article enregistré.');
      this.router.navigate(['/connaissances', a.id]);
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
}
