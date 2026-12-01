import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { Page, TicketSummary, CHANNEL_LABELS } from '../../core/models';
import { UI } from '../../shared/ui';

const COLUMNS = [
  { key: 'nouveau', label: 'À qualifier', statuses: ['nouveau'] },
  { key: 'attente', label: 'Qualifiés / validation', statuses: ['qualifie', 'attente_validation'] },
  { key: 'pris', label: 'Pris en charge', statuses: ['pris_en_charge'] },
  { key: 'en_cours', label: 'En cours', statuses: ['en_cours', 'contourne'] },
  { key: 'suspendu', label: 'En attente', statuses: ['attente_demandeur', 'attente_fournisseur'] },
  { key: 'resolu', label: 'Résolus', statuses: ['resolu'] },
];

@Component({
  selector: 'app-ticket-list',
  imports: [FormsModule, RouterLink, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './ticket-list.component.html',
  styleUrl: './ticket-list.component.scss',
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
  readonly view = signal<'list' | 'kanban'>('list');
  readonly selected = signal<Set<number>>(new Set());
  readonly bulkTag = signal(false);
  bulkTagText = '';
  bulkAssignee: number | null = null;
  f: any = { scope: 'open', q: '', status: '', type: '', priority: '', category_id: '', group_id: '', tag: '', sort: 'registered_at', dir: 'desc', page: 1 };

  readonly scopes = [
    { key: 'open', label: 'Ouverts' }, { key: 'to_qualify', label: 'À qualifier' }, { key: 'assigned', label: 'Affectés à moi' },
    { key: 'groups', label: 'Mes groupes' }, { key: 'unassigned', label: 'Non affectés' }, { key: 'at_risk', label: 'À risque' },
    { key: 'late', label: 'En retard' }, { key: 'p1', label: 'P1 en cours' }, { key: 'security', label: 'Sécurité' }, { key: '', label: 'Tous' },
  ];
  readonly columns = COLUMNS;
  readonly statuses = computed(() => Object.entries(this.lookups.data()?.statuses ?? {}));
  readonly canExport = computed(() => this.auth.isAgent() || this.auth.hasRole('dsi', 'admin'));
  readonly canCreate = computed(() => this.auth.isAgent() || !this.auth.hasRole('dsi', 'admin'));
  readonly allChecked = computed(() => !!this.page()?.data.length && this.page()!.data.every((t) => this.selected().has(t.id)));
  readonly board = computed(() => {
    const data = this.page()?.data ?? [];
    return COLUMNS.map((c) => ({ ...c, items: data.filter((t) => c.statuses.includes(t.status)) }));
  });

  ngOnInit(): void {
    this.lookups.load();
    this.mine.set(this.route.snapshot.data['mine'] === true);
    const saved = localStorage.getItem('syshelpdesk.vue');
    if (saved === 'kanban' && !this.mine()) this.view.set('kanban');
    this.route.queryParamMap.subscribe((q) => {
      if (q.get('vue') === 'kanban' && !this.mine()) this.view.set('kanban');
      this.f = { ...this.f, scope: this.mine() ? 'mine' : (q.get('scope') ?? 'open'), q: q.get('q') ?? '', status: q.get('status') ?? '', tag: q.get('tag') ?? '', page: Number(q.get('page') ?? 1) };
      this.load();
    });
  }

  setView(v: 'list' | 'kanban'): void {
    this.view.set(v);
    localStorage.setItem('syshelpdesk.vue', v);
    this.load();
  }

  channel(c: string): string { return CHANNEL_LABELS[c] ?? c; }
  hasFilters(): boolean { return !!(this.f.q || this.f.status || this.f.type || this.f.priority || this.f.category_id || this.f.group_id || this.f.tag); }

  async load(): Promise<void> {
    this.loading.set(true);
    try {
      const params = { ...this.f, per_page: this.view() === 'kanban' ? 100 : 25 };
      if (this.view() === 'kanban' && params.scope === '') params.scope = 'open';
      this.page.set(await this.api.get<Page<TicketSummary>>('/tickets', params));
      this.selected.set(new Set());
    } catch (e) {
      this.toast.error(errorMessage(e));
    } finally {
      this.loading.set(false);
    }
  }

  apply(): void { this.f.page = 1; this.load(); }
  setScope(s: string): void { this.router.navigate([], { queryParams: { scope: s || null }, queryParamsHandling: 'replace' }); }
  reset(): void { this.f = { ...this.f, q: '', status: '', type: '', priority: '', category_id: '', group_id: '', tag: '', page: 1 }; this.load(); }
  goPage(p: number): void { this.f.page = p; this.load(); }
  sort(col: string): void { this.f.dir = this.f.sort === col && this.f.dir === 'desc' ? 'asc' : 'desc'; this.f.sort = col; this.load(); }
  filterTag(t: string, e: Event): void { e.stopPropagation(); this.f.tag = t; this.apply(); }

  toggle(id: number, e: Event): void {
    e.stopPropagation();
    const s = new Set(this.selected());
    s.has(id) ? s.delete(id) : s.add(id);
    this.selected.set(s);
  }
  clearSel(): void { this.selected.set(new Set()); }

  toggleAll(): void {
    this.selected.set(this.allChecked() ? new Set() : new Set(this.page()?.data.map((t) => t.id)));
  }

  async bulk(action: 'assign' | 'tags' | 'follow' | 'take_charge', extra: any = {}): Promise<void> {
    try {
      const r = await this.api.post('/tickets-bulk', { ids: [...this.selected()], action, ...extra });
      this.toast.show(`${r.done} ticket(s) mis à jour${r.skipped.length ? ` — ${r.skipped.length} non modifiable(s) dans leur état actuel` : ''}.`);
      this.bulkTag.set(false);
      this.bulkTagText = '';
      this.load();
    } catch (e) { this.toast.error(errorMessage(e)); }
  }

  assignTo(): void {
    if (!this.bulkAssignee) return;
    this.bulk('assign', { assignee_id: this.bulkAssignee });
  }

  async exportCsv(): Promise<void> {
    try { await this.api.download('/tickets/export', this.f, 'tickets.csv'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
}
