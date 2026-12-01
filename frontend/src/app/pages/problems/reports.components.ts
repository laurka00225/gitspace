import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { ToastService } from '../../core/ui.service';
import { UI } from '../../shared/ui';

const STATUS: Record<string, string> = { a_rediger: 'À rédiger', soumis: 'Soumis', valide: 'Validé' };

/** Rapports d'incident (EF-80, EF-83). */
@Component({
  selector: 'app-reports',
  imports: [DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head"><div><h1>Rapports d'incident</h1><div class="sub">À rendre sous 2 jours ouvrés après un P1 ou des P2 répétés, validés par le Responsable Système</div></div></div>
    <div class="card table-wrap">
      <table class="table">
        <thead><tr><th>Ticket</th><th>Origine</th><th>Rédacteur</th><th>Échéance</th><th>Statut</th><th>Validé par</th></tr></thead>
        <tbody>
          @for (r of items(); track r.id) {
            <tr class="link" (click)="router.navigate(['/rapports', r.id])">
              <td><app-prio [value]="r.ticket?.priority" /> <span class="mono">{{ r.ticket?.number }}</span> {{ r.ticket?.title }}</td>
              <td><span class="badge">{{ r.origin === 'p1' ? 'P1' : 'P2 répétés' }}</span></td>
              <td>{{ r.author?.name ?? '—' }}</td>
              <td [class.late]="r.late">{{ r.due_at | date: 'dd/MM/yyyy HH:mm' }} @if (r.late) { <span class="badge danger">En retard</span> }</td>
              <td><span class="badge {{ r.status === 'valide' ? 'ok' : r.status === 'soumis' ? 'info' : 'warn' }}">{{ status[r.status] }}</span></td>
              <td>{{ r.validator?.name ?? '—' }}</td>
            </tr>
          } @empty { <tr><td colspan="6"><app-empty icon="file" text="Aucun rapport d'incident." /></td></tr> }
        </tbody>
      </table>
    </div>
  </div>`,
  styles: ['.late{color:var(--danger);font-weight:600}'],
})
export class ReportsComponent implements OnInit {
  private api = inject(ApiService);
  router = inject(Router);
  readonly items = signal<any[]>([]);
  status = STATUS;
  async ngOnInit(): Promise<void> { this.items.set(await this.api.get('/reports')); }
}

@Component({
  selector: 'app-report-edit',
  imports: [RouterLink, FormsModule, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  @if (r(); as r) {
  <div class="page narrow">
    <a routerLink="/rapports" class="back"><app-icon name="arrowLeft" [size]="16" />Rapports d'incident</a>
    <div class="page-head">
      <div><h1>Rapport d'incident</h1><div class="sub"><a [routerLink]="['/tickets', r.ticket?.id]">{{ r.ticket?.number }}</a> — {{ r.ticket?.title }} · échéance {{ r.due_at | date: 'dd/MM/yyyy HH:mm' }}</div></div>
      <div class="row">
        <span class="badge {{ r.status === 'valide' ? 'ok' : 'warn' }}">{{ status[r.status] }}</span>
        <button class="btn" (click)="pdf()"><app-icon name="download" [size]="16" />PDF</button>
      </div>
    </div>
    <div class="card card-body stack">
      @for (f of fields; track f.key) {
        <div class="field"><label>{{ f.label }}</label><textarea class="input" [rows]="f.rows" [(ngModel)]="m[f.key]" [disabled]="!editable()"></textarea></div>
      }
    </div>
    <div class="row mt" style="justify-content:flex-end">
      @if (editable()) {
        <button class="btn" (click)="save(false)">Enregistrer le brouillon</button>
        <button class="btn primary" (click)="save(true)">Soumettre au Responsable Système</button>
      }
      @if (r.status === 'soumis' && auth.hasRole('responsable_systeme')) { <button class="btn success" (click)="validate()"><app-icon name="check" [size]="16" />Valider le rapport</button> }
    </div>
  </div>
  }`,
  styles: ['.narrow{max-width:960px}.back{display:inline-flex;gap:6px;align-items:center;color:var(--text-2);margin-bottom:10px}'],
})
export class ReportEditComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private toast = inject(ToastService);
  private cdr = inject(ChangeDetectorRef);
  auth = inject(AuthService);
  readonly r = signal<any>(null);
  readonly editable = computed(() => this.r()?.status !== 'valide' && this.auth.hasRole('technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte'));
  status = STATUS;
  m: any = {};
  fields = [
    { key: 'chronology', label: 'Chronologie (générée depuis l\'historique du ticket)', rows: 8 },
    { key: 'impact', label: 'Impact (services, utilisateurs, durée)', rows: 3 },
    { key: 'cause', label: 'Cause', rows: 3 },
    { key: 'actions', label: 'Actions menées et actions correctives', rows: 4 },
    { key: 'lessons', label: 'Enseignements', rows: 3 },
  ];
  async ngOnInit(): Promise<void> { this.set(await this.api.get(`/reports/${this.route.snapshot.paramMap.get('id')}`)); }
  private set(r: any): void { this.m = { ...r }; this.r.set(r); this.cdr.markForCheck(); }
  async save(submit: boolean): Promise<void> {
    try { this.set(await this.api.put(`/reports/${this.r().id}`, { ...this.m, submit })); this.toast.show(submit ? 'Rapport soumis pour validation.' : 'Brouillon enregistré.'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
  async validate(): Promise<void> {
    try { this.set(await this.api.post(`/reports/${this.r().id}/validate`)); this.toast.show('Rapport validé.'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }
  pdf(): void { this.api.download(`/reports/${this.r().id}/pdf`, undefined, 'rapport.pdf').catch((e) => this.toast.error(errorMessage(e))); }
}
