import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService, errorMessage } from '../core/api.service';
import { ToastService } from '../core/ui.service';
import { UI } from '../shared/ui';

/** Indicateurs de la §9 et rapport mensuel (EF-121 à EF-125). */
@Component({
  selector: 'app-kpi',
  imports: [FormsModule, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head">
      <div><h1>Indicateurs</h1><div class="sub">Tableau de bord mensuel à transmettre à la DSI avant le 5 du mois suivant</div></div>
      <div class="row">
        <div class="seg"><button [class.on]="view() === 'month'" (click)="view.set('month')">Mensuel</button><button [class.on]="view() === 'quarter'" (click)="view.set('quarter'); loadQuarter()">Trimestriel</button></div>
        @if (view() === 'month') {
          <input class="input" type="month" [(ngModel)]="period" (change)="load()" style="width:170px" />
          <button class="btn" (click)="exp('csv')"><app-icon name="download" [size]="16" />Excel</button>
          <button class="btn primary" (click)="exp('pdf')"><app-icon name="download" [size]="16" />Rapport PDF</button>
        } @else {
          <select class="input" [(ngModel)]="quarter" (change)="loadQuarter()" style="width:110px">@for (q of [1,2,3,4]; track q) { <option [ngValue]="q">T{{ q }}</option> }</select>
          <input class="input" type="number" [(ngModel)]="year" (change)="loadQuarter()" style="width:100px" />
        }
      </div>
    </div>

    @if (view() === 'month') {
      @if (d(); as d) {
        <div class="grid cols-4">
          @for (k of cards; track k.key) {
            <div class="card kpi">
              <span class="label">{{ k.label }}</span>
              <span class="value">{{ d.global[k.key] ?? '—' }}<small>{{ d.global[k.key] !== null ? k.unit : '' }}</small></span>
              <div class="row between">
                <span class="hint">Objectif {{ k.target }}</span>
                @if (d.compliance[k.c] === true) { <span class="badge ok"><app-icon name="check" [size]="12" />Atteint</span> }
                @else if (d.compliance[k.c] === false) { <span class="badge danger">Non atteint</span> }
                @else { <span class="badge">n/a</span> }
              </div>
            </div>
          }
        </div>

        <div class="grid cols-4 mt">
          <div class="card kpi"><span class="label">Tickets reçus</span><span class="value">{{ d.global.received }}</span><span class="hint">{{ d.global.incidents }} incidents · {{ d.global.requests }} demandes</span></div>
          <div class="card kpi"><span class="label">Résolus</span><span class="value">{{ d.global.resolved }}</span><span class="hint">{{ d.global.closed }} clos</span></div>
          <div class="card kpi"><span class="label">Satisfaction</span><span class="value">{{ d.global.satisfaction ?? '—' }}<small>/5</small></span><span class="hint">{{ d.global.surveys }} réponse(s) · objectif ≥ 4</span></div>
          <div class="card kpi"><span class="label">Disponibilité services critiques</span><span class="value">{{ d.global.availability ?? '—' }}<small>%</small></span><span class="hint">objectif ≥ 99,5 %</span></div>
        </div>

        <div class="card mt">
          <div class="card-head"><h3>Par priorité — objectif : 90 % des incidents de chaque priorité dans les délais</h3></div>
          <div class="table-wrap"><table class="table">
            <thead><tr><th>Priorité</th><th>Reçus</th><th>Résolus</th><th>Prise en compte</th><th>Résolution dans les délais</th><th>Délai moyen (hors suspensions)</th><th>Délai cible</th><th>Objectif 90 %</th></tr></thead>
            <tbody>
              @for (p of d.by_priority; track p.priority) {
                <tr>
                  <td>@if (p.priority === 'demande') { <span class="badge primary">Demandes</span> } @else { <app-prio [value]="p.priority" /> }</td>
                  <td>{{ p.received }}</td><td>{{ p.resolved }}</td>
                  <td>{{ p.ack_rate ?? '—' }}{{ p.ack_rate !== null ? ' %' : '' }}</td>
                  <td><div class="rate"><div class="progress {{ p.resolution_rate === null ? '' : p.resolution_rate >= 90 ? '' : 'danger' }}"><span [style.width.%]="p.resolution_rate ?? 0"></span></div>{{ p.resolution_rate ?? '—' }}{{ p.resolution_rate !== null ? ' %' : '' }}</div></td>
                  <td>{{ p.avg_effective_minutes | duration: p.priority !== 'P1' }}</td>
                  <td>{{ p.target_minutes | duration: p.priority !== 'P1' }}</td>
                  <td>@if (p.objective_90_met === true) { <span class="badge ok">Atteint</span> } @else if (p.objective_90_met === false) { <span class="badge danger">Non atteint</span> } @else { <span class="faint">—</span> }</td>
                </tr>
              }
            </tbody>
          </table></div>
        </div>

        <div class="grid cols-2 mt">
          <div class="card"><div class="card-head"><h3>Répartition par catégorie</h3></div><div class="card-body stack">
            @for (b of bars(d.by_category); track b.k) { <div class="hbar"><span>{{ b.k }}</span><div class="track"><span [style.width.%]="b.v * 100 / max(d.by_category)"></span></div><strong>{{ b.v }}</strong></div> }
            @empty { <span class="faint">Aucune donnée.</span> }
          </div></div>
          <div class="card"><div class="card-head"><h3>Services critiques</h3></div><div class="card-body stack">
            @for (a of d.availability; track a.service) { <div class="hbar"><span>{{ a.service }}</span><div class="track"><span [class.bad]="a.availability < 99.5" [style.width.%]="a.availability"></span></div><strong>{{ a.availability }} %</strong></div> }
            <span class="faint">Calculée à partir des durées d'indisponibilité saisies sur les incidents.</span>
          </div></div>
        </div>
      }
    } @else if (q(); as q) {
      <div class="card">
        <div class="card-head"><h3>Revue trimestrielle {{ q.period.label }}</h3></div>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Mois</th><th>Reçus</th><th>Prise en compte</th><th>Résolution</th><th>Niveau 1</th><th>Réouverture</th><th>Stock en retard</th><th>Satisfaction</th></tr></thead>
          <tbody>@for (m of q.months; track m.label) {
            <tr><td><strong>{{ m.label }}</strong></td><td>{{ m.received }}</td><td>{{ pct(m.ack_rate) }}</td><td>{{ pct(m.resolution_rate) }}</td><td>{{ pct(m.n1_rate) }}</td><td>{{ pct(m.reopen_rate) }}</td><td>{{ m.late_stock }}</td><td>{{ m.satisfaction ?? '—' }}</td></tr>
          }</tbody>
        </table></div>
      </div>
      <div class="grid cols-2 mt">
        <div class="card"><div class="card-head"><h3>Incidents récurrents</h3></div><div class="card-body stack">
          @for (r of q.recurring; track r.label) { <div class="hbar"><span>{{ r.label }}</span><div class="track"><span [style.width.%]="r.count * 100 / (q.recurring[0]?.count || 1)"></span></div><strong>{{ r.count }}</strong></div> }
          @empty { <span class="faint">Aucun incident.</span> }
        </div></div>
        <div class="card"><div class="card-head"><h3>Dépassements de délais par priorité</h3></div><div class="card-body stack">
          @for (p of ['P1','P2','P3','P4']; track p) { <div class="row"><app-prio [value]="p" /><strong>{{ q.overruns[p] ?? 0 }}</strong><span class="faint">incident(s) hors délai</span></div> }
        </div></div>
      </div>
    }
  </div>`,
  styles: [`.kpi .value small{font-size:14px;color:var(--text-3);margin-left:3px;font-weight:600}
    .seg{display:inline-flex;background:var(--surface-2);border:1px solid var(--border);border-radius:9px;padding:3px}
    .seg button{border:0;background:none;font:inherit;font-weight:600;color:var(--text-2);padding:5px 12px;border-radius:7px;cursor:pointer}.seg button.on{background: var(--surface);color:var(--text);box-shadow:0 1px 3px rgba(0,0,0,.1)}
    .rate{display:flex;align-items:center;gap:8px}.rate .progress{width:80px}
    .hbar{display:grid;grid-template-columns:minmax(120px,40%) 1fr 64px;gap:10px;align-items:center;font-size:13px}.hbar strong{text-align:right}
    .track{height:8px;background:#eef1f6;border-radius:99px;overflow:hidden}.track span{display:block;height:100%;background:var(--primary);border-radius:inherit}.track span.bad{background:var(--danger)}`],
})
export class KpiComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  readonly d = signal<any>(null);
  readonly q = signal<any>(null);
  readonly view = signal<'month' | 'quarter'>('month');
  period = '';
  year = new Date().getFullYear();
  quarter = Math.ceil((new Date().getMonth() + 1) / 3);
  cards = [
    { key: 'ack_rate', c: 'ack', label: 'Respect du délai de prise en compte', unit: ' %', target: '≥ 95 %' },
    { key: 'resolution_rate', c: 'resolution', label: 'Respect du délai de résolution', unit: ' %', target: '≥ 90 %' },
    { key: 'n1_rate', c: 'n1', label: 'Résolution au premier niveau', unit: ' %', target: '≥ 60 %' },
    { key: 'reopen_rate', c: 'reopen', label: 'Taux de réouverture', unit: ' %', target: '≤ 5 %' },
    { key: 'late_stock', c: 'late_stock', label: 'Stock de tickets en retard (fin de mois)', unit: '', target: 'en baisse' },
  ];

  ngOnInit(): void {
    const n = new Date();
    n.setDate(1);
    n.setMonth(n.getMonth() - 1); // par défaut : le mois écoulé, objet du rapport mensuel
    this.period = `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}`;
    this.load();
  }
  private ym(): { year: number; month: number } { const [y, m] = this.period.split('-').map(Number); return { year: y, month: m }; }
  async load(): Promise<void> { try { this.d.set(await this.api.get('/kpi/monthly', this.ym())); } catch (e) { this.toast.error(errorMessage(e)); } }
  async loadQuarter(): Promise<void> { try { this.q.set(await this.api.get('/kpi/quarterly', { year: this.year, quarter: this.quarter })); } catch (e) { this.toast.error(errorMessage(e)); } }
  exp(format: 'csv' | 'pdf'): void { this.api.download('/kpi/monthly/export', { ...this.ym(), format }, `rapport.${format}`).catch((e) => this.toast.error(errorMessage(e))); }
  bars(o: Record<string, number>): { k: string; v: number }[] { return Object.entries(o ?? {}).map(([k, v]) => ({ k, v })); }
  max(o: Record<string, number>): number { return Math.max(1, ...Object.values(o ?? {})); }
  pct(v: number | null): string { return v === null || v === undefined ? '—' : v + ' %'; }
}
