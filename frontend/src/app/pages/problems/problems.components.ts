import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { UI } from '../../shared/ui';

export const PROBLEM_STATUS: Record<string, string> = { ouvert: 'Ouvert', analyse: 'Analyse', cause_identifiee: 'Cause identifiée', resolu: 'Résolu', clos: 'Clos' };
const ORIGIN: Record<string, string> = { p1: 'Après un P1', p2_repetes: 'P2 répétés', manuel: 'Manuel' };

/** Problèmes (EF-82). */
@Component({
  selector: 'app-problems',
  imports: [FormsModule, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head">
      <div><h1>Problèmes</h1><div class="sub">Causes racines d'incidents majeurs ou répétitifs</div></div>
      @if (canEdit()) { <button class="btn primary" (click)="creating.set(true)"><app-icon name="plus" />Ouvrir un problème</button> }
    </div>
    <div class="card table-wrap">
      <table class="table">
        <thead><tr><th>N°</th><th>Titre</th><th>Origine</th><th>Incidents</th><th>Responsable</th><th>Statut</th><th>Ouvert le</th></tr></thead>
        <tbody>
          @for (p of items(); track p.id) {
            <tr class="link" (click)="router.navigate(['/problemes', p.id])">
              <td class="mono">{{ p.number }}</td><td class="title-cell">{{ p.title }}<small>{{ p.category?.name }}{{ p.it_service ? ' / ' + p.it_service.name : '' }}</small></td>
              <td><span class="badge">{{ origin[p.origin] ?? p.origin }}</span></td><td>{{ p.tickets_count }}</td><td>{{ p.owner?.name ?? '—' }}</td>
              <td><span class="badge {{ p.status === 'clos' || p.status === 'resolu' ? 'ok' : 'warn' }}">{{ status[p.status] }}</span></td>
              <td>{{ p.created_at | date: 'dd/MM/yyyy' }}</td>
            </tr>
          } @empty { <tr><td colspan="7"><app-empty icon="bug" text="Aucun problème ouvert." /></td></tr> }
        </tbody>
      </table>
    </div>
  </div>
  @if (creating()) {
    <app-modal title="Ouvrir un problème" (closed)="creating.set(false)">
      <div class="field"><label class="req">Titre</label><input class="input" [(ngModel)]="m.title" /></div>
      <div class="field"><label>Description</label><textarea class="input" rows="3" [(ngModel)]="m.description"></textarea></div>
      <div class="field"><label>Catégorie</label><select class="input" [(ngModel)]="m.category_id"><option [ngValue]="null">—</option>@for (c of lk.data()?.categories; track c.id) { <option [ngValue]="c.id">{{ c.name }}</option> }</select></div>
      <ng-container foot><button class="btn" (click)="creating.set(false)">Annuler</button><button class="btn primary" [disabled]="!m.title" (click)="create()">Créer</button></ng-container>
    </app-modal>
  }`,
})
export class ProblemsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  router = inject(Router);
  auth = inject(AuthService);
  lk = inject(LookupService);
  readonly items = signal<any[]>([]);
  readonly creating = signal(false);
  readonly canEdit = computed(() => this.auth.hasRole('technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte'));
  status = PROBLEM_STATUS;
  origin = ORIGIN;
  m: any = { title: '', description: '', category_id: null };
  async ngOnInit(): Promise<void> { this.lk.load(); this.items.set(await this.api.get('/problems')); }
  async create(): Promise<void> {
    try { const p = await this.api.post('/problems', this.m); this.router.navigate(['/problemes', p.id]); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
}

@Component({
  selector: 'app-problem-detail',
  imports: [RouterLink, FormsModule, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  @if (p(); as p) {
  <div class="page">
    <a routerLink="/problemes" class="back"><app-icon name="arrowLeft" [size]="16" />Problèmes</a>
    <div class="page-head"><div><span class="mono faint">{{ p.number }}</span><h1>{{ p.title }}</h1></div>
      <span class="badge {{ p.status === 'clos' || p.status === 'resolu' ? 'ok' : 'warn' }}">{{ status[p.status] }}</span></div>
    <div class="grid two">
      <div class="card card-body stack">
        <div class="form-grid">
          <div class="field full"><label>Titre</label><input class="input" [(ngModel)]="m.title" [disabled]="!canEdit()" /></div>
          <div class="field"><label>Statut</label><select class="input" [(ngModel)]="m.status" [disabled]="!canEdit()">@for (s of statuses; track s[0]) { <option [value]="s[0]">{{ s[1] }}</option> }</select></div>
          <div class="field"><label>Responsable</label><select class="input" [(ngModel)]="m.owner_id" [disabled]="!canEdit()"><option [ngValue]="null">—</option>@for (a of lk.data()?.agents; track a.id) { <option [ngValue]="a.id">{{ a.name }}</option> }</select></div>
          <div class="field full"><label>Description</label><textarea class="input" rows="3" [(ngModel)]="m.description" [disabled]="!canEdit()"></textarea></div>
          <div class="field full"><label>Cause racine</label><textarea class="input" rows="3" [(ngModel)]="m.root_cause" [disabled]="!canEdit()"></textarea></div>
          <div class="field full"><label>Solution de contournement connue</label><textarea class="input" rows="2" [(ngModel)]="m.workaround" [disabled]="!canEdit()"></textarea></div>
          <div class="field full"><label>Actions correctives</label><textarea class="input" rows="3" [(ngModel)]="m.corrective_actions" [disabled]="!canEdit()"></textarea></div>
        </div>
        @if (canEdit()) { <div class="row" style="justify-content:flex-end"><button class="btn primary" (click)="save()">Enregistrer</button></div> }
      </div>
      <div class="stack">
        <div class="card"><div class="card-head"><h3>Incidents liés ({{ p.tickets.length }})</h3></div>
          <div class="card-body stack">
            @for (t of p.tickets; track t.id) {
              <div class="row"><app-prio [value]="t.priority" /><a [routerLink]="['/tickets', t.id]" class="mono">{{ t.number }}</a><span class="spacer">{{ t.title }}</span>
                @if (canEdit()) { <button class="btn ghost sm icon" title="Délier" (click)="link(t.id, true)"><app-icon name="x" [size]="14" /></button> }</div>
            } @empty { <span class="faint">Aucun incident lié.</span> }
            @if (canEdit()) { <div class="row"><input class="input" type="number" placeholder="ID du ticket à lier" [(ngModel)]="ticketId" style="flex:1" /><button class="btn sm" [disabled]="!ticketId" (click)="link(ticketId!, false)">Lier</button></div> }
          </div></div>
        <div class="card"><div class="card-head"><h3>Rapports d'incident</h3></div>
          <div class="card-body stack">@for (r of p.reports; track r.id) { <a [routerLink]="['/rapports', r.id]">{{ r.ticket?.number ?? 'Rapport' }} — {{ r.status === 'valide' ? 'validé' : 'à rendre le ' + (r.due_at | date: 'dd/MM HH:mm') }}</a> } @empty { <span class="faint">Aucun rapport.</span> }</div></div>
      </div>
    </div>
  </div>
  }`,
  styles: ['.back{display:inline-flex;gap:6px;align-items:center;color:var(--text-2);margin-bottom:10px}.two{grid-template-columns:minmax(0,1.4fr) minmax(0,1fr)}@media(max-width:1000px){.two{grid-template-columns:1fr}}'],
})
export class ProblemDetailComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private toast = inject(ToastService);
  private cdr = inject(ChangeDetectorRef);
  auth = inject(AuthService);
  lk = inject(LookupService);
  readonly p = signal<any>(null);
  readonly canEdit = computed(() => this.auth.hasRole('technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte'));
  status = PROBLEM_STATUS;
  statuses = Object.entries(PROBLEM_STATUS);
  m: any = {};
  ticketId: number | null = null;

  async ngOnInit(): Promise<void> { this.lk.load(); this.set(await this.api.get(`/problems/${this.route.snapshot.paramMap.get('id')}`)); }
  private set(p: any): void { this.m = { ...p }; this.p.set(p); this.cdr.markForCheck(); }
  async save(): Promise<void> {
    try { this.set(await this.api.put(`/problems/${this.p().id}`, this.m)); this.toast.show('Problème mis à jour.'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
  async link(id: number, detach: boolean): Promise<void> {
    try { this.set(await this.api.post(`/problems/${this.p().id}/tickets`, { ticket_id: id, detach })); this.ticketId = null; }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
}
