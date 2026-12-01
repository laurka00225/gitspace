import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../core/api.service';
import { ToastService } from '../core/ui.service';
import { UI } from '../shared/ui';

/** Demandes à valider (EF-50 à EF-53). */
@Component({
  selector: 'app-approvals',
  imports: [RouterLink, FormsModule, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head"><div><h1>Validations</h1><div class="sub">Demandes soumises à votre approbation (ou à celle d'une personne qui vous a délégué)</div></div></div>
    <div class="tabs">
      <button [class.active]="state() === 'pending'" (click)="setState('pending')">À traiter</button>
      <button [class.active]="state() === 'done'" (click)="setState('done')">Historique</button>
    </div>
    <div class="stack">
      @for (a of items(); track a.id) {
        <div class="card ap">
          <div class="ap-main">
            <div class="row"><a class="mono" [routerLink]="['/tickets', a.ticket?.id]">{{ a.ticket?.number }}</a><span class="badge violet">{{ a.ticket?.catalog }}</span>
              @if (a.delegated) { <span class="badge warn">Délégation de {{ a.approver }}</span> }
              <span class="faint">demandée {{ a.requested_at | ago }}</span></div>
            <h3>{{ a.ticket?.title }}</h3>
            <div class="muted">Demandeur : {{ a.ticket?.requester }}</div>
            @if (a.ticket?.form_data) {
              <dl class="kv">@for (f of entries(a.ticket.form_data); track f[0]) { <dt>{{ f[0].replaceAll('_', ' ') }}</dt><dd>{{ f[1] === true ? 'Oui' : f[1] === false ? 'Non' : f[1] }}</dd> }</dl>
            }
          </div>
          <div class="ap-side">
            @if (a.decision === 'en_attente') {
              @if (refusing() === a.id) {
                <textarea class="input" rows="3" placeholder="Motif du refus (obligatoire)" [(ngModel)]="reason"></textarea>
                <div class="row"><button class="btn sm" (click)="refusing.set(null)">Annuler</button><button class="btn danger sm" [disabled]="!reason.trim()" (click)="decide(a, false)">Confirmer le refus</button></div>
              } @else {
                <button class="btn success" (click)="decide(a, true)"><app-icon name="check" [size]="16" />Approuver</button>
                <button class="btn" (click)="refusing.set(a.id); reason = ''"><app-icon name="x" [size]="16" />Refuser</button>
              }
            } @else {
              <span class="badge {{ a.decision === 'approuve' ? 'ok' : 'danger' }}">{{ a.decision === 'approuve' ? 'Approuvée' : 'Refusée' }}</span>
              <span class="faint">{{ a.decided_at | date: 'dd/MM/yyyy HH:mm' }}</span>
              @if (a.reason) { <span class="faint">{{ a.reason }}</span> }
            }
          </div>
        </div>
      } @empty { <div class="card"><app-empty icon="checkCircle" [text]="state() === 'pending' ? 'Aucune demande en attente de votre validation.' : 'Aucune décision.'" /></div> }
    </div>
  </div>`,
  styles: [`.ap{display:flex;gap:20px;padding:18px 20px;flex-wrap:wrap}.ap-main{flex:1;min-width:260px;display:flex;flex-direction:column;gap:6px}.ap-side{width:240px;display:flex;flex-direction:column;gap:8px;justify-content:center}.kv{margin-top:6px}`],
})
export class ApprovalsComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  readonly items = signal<any[]>([]);
  readonly state = signal<'pending' | 'done'>('pending');
  readonly refusing = signal<number | null>(null);
  reason = '';

  ngOnInit(): void { this.load(); }
  setState(s: 'pending' | 'done'): void { this.state.set(s); this.load(); }
  async load(): Promise<void> { this.items.set(await this.api.get('/approvals', { state: this.state() })); }
  entries(o: any): [string, any][] { return Object.entries(o ?? {}).filter(([k]) => k !== 'proprietaire_id'); }

  async decide(a: any, approve: boolean): Promise<void> {
    try {
      await this.api.post(`/tickets/${a.ticket.id}/actions/approve`, { approve, reason: approve ? null : this.reason });
      this.toast.show(approve ? 'Demande approuvée : le délai de réalisation démarre.' : 'Demande refusée, le demandeur est informé.');
      this.refusing.set(null);
      this.load();
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
}
