import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { Page, TicketSummary, CHANNEL_LABELS } from '../../core/models';
import { UI } from '../../shared/ui';

@Component({
  selector: 'app-ticket-list',
  imports: [FormsModule, RouterLink, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head">
      <div><h1>{{ mine() ? 'Mes demandes' : 'Tickets' }}</h1>
        <div class="sub">{{ page()?.total ?? 0 }} ticket(s){{ mine() ? '' : ' — incidents et demandes de service' }}</div></div>
      <div class="row">
        @if (!mine() && canExport()) { <button class="btn" (click)="exportCsv()"><app-icon name="download" />Exporter (Excel)</button> }
        @if (canCreate()) { <a class="btn primary" routerLink="/tickets/nouveau"><app-icon name="plus" />{{ mine() ? 'Nouvelle saisine' : 'Enregistrer une saisine' }}</a> }
      </div>
    </div>

    @if (!mine()) {
      <div class="chips mb">
        @for (s of scopes; track s.key) {
          <button class="chip" [class.active]="f.scope === s.key" (click)="setScope(s.key)">{{ s.label }}</button>
        }
      </div>
    }

    <div class="card">
      <div class="filters">
        <div class="search-in"><app-icon name="search" [size]="16" /><input class="input" placeholder="Numéro, titre, description…" [(ngModel)]="f.q" (keyup.enter)="apply()" /></div>
        <select class="input" [(ngModel)]="f.status" (change)="apply()"><option value="">Tous les statuts</option>
          @for (s of statuses(); track s[0]) { <option [value]="s[0]">{{ s[1] }}</option> }</select>
        <select class="input" [(ngModel)]="f.type" (change)="apply()"><option value="">Incidents et demandes</option><option value="incident">Incidents</option><option value="demande">Demandes</option></select>
        @if (!mine()) {
          <select class="input" [(ngModel)]="f.priority" (change)="apply()"><option value="">Toutes priorités</option>@for (p of ['P1','P2','P3','P4']; track p) { <option [value]="p">{{ p }}</option> }</select>
          <select class="input" [(ngModel)]="f.category_id" (change)="apply()"><option value="">Toutes catégories</option>
            @for (c of lookups.data()?.categories; track c.id) { <option [value]="c.id">{{ c.name }}</option> }</select>
          <select class="input" [(ngModel)]="f.group_id" (change)="apply()"><option value="">Tous les groupes</option>
            @for (g of lookups.data()?.groups; track g.id) { <option [value]="g.id">{{ g.name }}</option> }</select>
        }
        @if (hasFilters()) { <button class="btn ghost" (click)="reset()"><app-icon name="x" [size]="16" />Effacer</button> }
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr>
            <th class="sortable" (click)="sort('number')">N°</th>
            <th>Prio.</th><th>Sujet</th><th>Statut</th>
            @if (!mine()) { <th>Demandeur</th><th>Affecté à</th> } @else { <th>Technicien</th> }
            <th class="sortable" (click)="sort('registered_at')">Enregistré</th><th>Délai</th>
          </tr></thead>
          <tbody>
            @for (t of page()?.data; track t.id) {
              <tr class="link" (click)="router.navigate(['/tickets', t.id])">
                <td class="mono nowrap">{{ t.number }}</td>
                <td><app-prio [value]="t.priority" /></td>
                <td class="title-cell">
                  @if (t.is_security) { <app-icon name="shield" [size]="14" class="sec" /> }
                  {{ t.title }}
                  <small>{{ t.type === 'incident' ? 'Incident' : t.type === 'demande' ? 'Demande' : 'À qualifier' }}{{ t.catalog ? ' · ' + t.catalog : t.category ? ' · ' + t.category : '' }} · {{ channel(t.channel) }}</small>
                </td>
                <td><app-status [status]="t.status" [label]="t.status_label" /></td>
                @if (!mine()) { <td>{{ t.requester }}</td><td>{{ t.assignee ?? '' }}<small class="faint block">{{ t.group }}</small></td> }
                @else { <td>{{ t.assignee ?? '—' }}</td> }
                <td class="nowrap">{{ t.registered_at | date: 'dd/MM/yy HH:mm' }}</td>
                <td><app-sla [sla]="t.sla" /></td>
              </tr>
            } @empty {
              @if (!loading()) { <tr><td colspan="8"><app-empty text="Aucun ticket ne correspond à ces critères." /></td></tr> }
            }
            @if (loading() && !page()) { @for (i of [1,2,3,4,5]; track i) { <tr><td colspan="8"><div class="skeleton"></div></td></tr> } }
          </tbody>
        </table>
      </div>
      @if (page(); as p) {
        @if (p.last_page > 1) {
          <div class="card-foot row between">
            <span class="faint">Page {{ p.current_page }} / {{ p.last_page }}</span>
            <div class="row">
              <button class="btn sm" [disabled]="p.current_page <= 1" (click)="goPage(p.current_page - 1)">Précédent</button>
              <button class="btn sm" [disabled]="p.current_page >= p.last_page" (click)="goPage(p.current_page + 1)">Suivant</button>
            </div>
          </div>
        }
      }
    </div>
  </div>`,
  styles: [`
    .filters{display:flex;gap:10px;padding:14px 16px;border-bottom:1px solid var(--border);flex-wrap:wrap}
    .filters select{width:auto;min-width:150px}
    .search-in{position:relative;flex:1;min-width:220px}.search-in app-icon{position:absolute;left:11px;top:11px;color:var(--text-3)}.search-in input{padding-left:34px}
    .sec{color:var(--danger);vertical-align:-2px}
    .block{display:block}
    th.sortable{cursor:pointer}
  `],
})
export class TicketListComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  router = inject(Router);
  auth = inject(AuthService);
  lookups = inject(LookupService);
  private toast = inject(ToastService);

  readonly page = signal<Page<TicketSummary> | null>(null);
  readonly loading = signal(false);
  readonly mine = signal(false);
  f: any = { scope: 'open', q: '', status: '', type: '', priority: '', category_id: '', group_id: '', sort: 'registered_at', dir: 'desc', page: 1 };

  readonly scopes = [
    { key: 'open', label: 'Ouverts' }, { key: 'to_qualify', label: 'À qualifier' }, { key: 'assigned', label: 'Affectés à moi' },
    { key: 'groups', label: 'Mes groupes' }, { key: 'unassigned', label: 'Non affectés' }, { key: 'at_risk', label: 'À risque' },
    { key: 'late', label: 'En retard' }, { key: 'p1', label: 'P1 en cours' }, { key: 'security', label: 'Sécurité' }, { key: '', label: 'Tous' },
  ];
  readonly statuses = computed(() => Object.entries(this.lookups.data()?.statuses ?? {}));
  readonly canExport = computed(() => this.auth.isAgent() || this.auth.hasRole('dsi', 'admin'));
  readonly canCreate = computed(() => this.auth.isAgent() || !this.auth.hasRole('dsi', 'admin'));

  ngOnInit(): void {
    this.lookups.load();
    this.mine.set(this.route.snapshot.data['mine'] === true);
    this.route.queryParamMap.subscribe((q) => {
      this.f = { ...this.f, scope: this.mine() ? 'mine' : (q.get('scope') ?? 'open'), q: q.get('q') ?? '', status: q.get('status') ?? '', page: Number(q.get('page') ?? 1) };
      if (this.mine() && q.get('scope') === 'open') this.f.scope = 'mine';
      this.load();
    });
  }

  channel(c: string): string { return CHANNEL_LABELS[c] ?? c; }
  hasFilters(): boolean { return !!(this.f.q || this.f.status || this.f.type || this.f.priority || this.f.category_id || this.f.group_id); }

  async load(): Promise<void> {
    this.loading.set(true);
    try {
      const params = { ...this.f };
      if (this.mine() && this.route.snapshot.queryParamMap.get('scope') === 'open') params.status = params.status || '';
      this.page.set(await this.api.get<Page<TicketSummary>>('/tickets', params));
    } catch (e) {
      this.toast.error(errorMessage(e));
    } finally {
      this.loading.set(false);
    }
  }

  apply(): void { this.f.page = 1; this.load(); }
  setScope(s: string): void { this.router.navigate([], { queryParams: { scope: s || null }, queryParamsHandling: 'replace' }); }
  reset(): void { this.f = { ...this.f, q: '', status: '', type: '', priority: '', category_id: '', group_id: '', page: 1 }; this.load(); }
  goPage(p: number): void { this.f.page = p; this.load(); }
  sort(col: string): void { this.f.dir = this.f.sort === col && this.f.dir === 'desc' ? 'asc' : 'desc'; this.f.sort = col; this.load(); }

  async exportCsv(): Promise<void> {
    try { await this.api.download('/tickets/export', this.f, 'tickets.csv'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
}
