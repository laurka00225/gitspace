import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { DatePipe } from '@angular/common';
import { ApiService, errorMessage } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { LookupService, ToastService } from '../core/ui.service';
import { UI } from '../shared/ui';

/** Planning d'astreinte (EF-95, EF-96). */
@Component({
  selector: 'app-oncall',
  imports: [FormsModule, DatePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head">
      <div><h1>Astreinte</h1><div class="sub">Hors heures ouvrées, les P1 sont notifiés au technicien d'astreinte du moment.</div></div>
      @if (canEdit()) { <button class="btn primary" (click)="edit({})"><app-icon name="plus" />Ajouter une période</button> }
    </div>
    @if (current(); as c) {
      <div class="card now"><span class="pulse"></span><div><small>D'astreinte en ce moment</small><strong>{{ c.user?.name }}</strong></div>
        <div class="tel"><app-icon name="phone" />{{ c.phone }}</div><span class="faint">jusqu'au {{ c.ends_at | date: 'EEEE d MMMM HH:mm' }}</span></div>
    }
    <div class="card table-wrap mt">
      <table class="table">
        <thead><tr><th>Technicien</th><th>Début</th><th>Fin</th><th>Numéro</th><th>Note</th><th></th></tr></thead>
        <tbody>
          @for (s of items(); track s.id) {
            <tr [class.cur]="s.id === current()?.id">
              <td><strong>{{ s.user?.name }}</strong></td><td>{{ s.starts_at | date: 'EEE dd/MM/yyyy HH:mm' }}</td><td>{{ s.ends_at | date: 'EEE dd/MM/yyyy HH:mm' }}</td>
              <td>{{ s.phone }}</td><td class="faint">{{ s.note }}</td>
              <td class="right">@if (canEdit()) { <button class="btn ghost sm icon" (click)="edit(s)"><app-icon name="edit" [size]="15" /></button><button class="btn ghost sm icon" (click)="remove(s)"><app-icon name="trash" [size]="15" /></button> }</td>
            </tr>
          } @empty { <tr><td colspan="6"><app-empty icon="calendar" text="Aucune période d'astreinte planifiée." /></td></tr> }
        </tbody>
      </table>
    </div>
  </div>
  @if (m()) {
    <app-modal [title]="m().id ? 'Modifier la période' : 'Nouvelle période d\\'astreinte'" (closed)="m.set(null)">
      <div class="field"><label class="req">Technicien</label><select class="input" [(ngModel)]="m().user_id"><option [ngValue]="undefined">—</option>@for (a of lk.data()?.agents; track a.id) { <option [ngValue]="a.id">{{ a.name }}</option> }</select></div>
      <div class="form-grid">
        <div class="field"><label class="req">Début</label><input class="input" type="datetime-local" [(ngModel)]="m().starts_at" /></div>
        <div class="field"><label class="req">Fin</label><input class="input" type="datetime-local" [(ngModel)]="m().ends_at" /></div>
      </div>
      <div class="field"><label class="req">Numéro d'astreinte</label><input class="input" [(ngModel)]="m().phone" /></div>
      <div class="field"><label>Note</label><input class="input" [(ngModel)]="m().note" /></div>
      <ng-container foot><button class="btn" (click)="m.set(null)">Annuler</button><button class="btn primary" (click)="save()">Enregistrer</button></ng-container>
    </app-modal>
  }`,
  styles: [`.now{display:flex;align-items:center;gap:18px;padding:18px 22px;flex-wrap:wrap;background:linear-gradient(120deg,#fff 40%,#ecfdf3)}
    .now small{display:block;color:var(--text-3)}.now strong{font-size:18px}.tel{display:flex;gap:8px;align-items:center;font-size:18px;font-weight:700;color:var(--ok)}
    .pulse{width:12px;height:12px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 0 rgba(15,157,88,.5);animation:p 1.8s infinite}
    @keyframes p{70%{box-shadow:0 0 0 12px rgba(15,157,88,0)}100%{box-shadow:0 0 0 0 rgba(15,157,88,0)}}
    tr.cur td{background:#f0fbf5}`],
})
export class OnCallComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  auth = inject(AuthService);
  lk = inject(LookupService);
  readonly items = signal<any[]>([]);
  readonly m = signal<any>(null);
  readonly canEdit = computed(() => this.auth.hasRole('responsable_systeme', 'admin'));
  readonly current = computed(() => this.items().find((s) => new Date(s.starts_at) <= new Date() && new Date(s.ends_at) > new Date()) ?? null);

  ngOnInit(): void { this.lk.load(); this.load(); }
  async load(): Promise<void> { this.items.set(await this.api.get('/on-call')); }
  private local(d?: string): string {
    if (!d) return '';
    const n = new Date(d);
    n.setMinutes(n.getMinutes() - n.getTimezoneOffset());
    return n.toISOString().slice(0, 16);
  }
  edit(s: any): void { this.m.set({ ...s, starts_at: this.local(s.starts_at), ends_at: this.local(s.ends_at), phone: s.phone ?? this.auth.user()?.on_call?.phone ?? '' }); }
  async save(): Promise<void> {
    const v = this.m();
    const body = { user_id: v.user_id, phone: v.phone, note: v.note, starts_at: new Date(v.starts_at).toISOString(), ends_at: new Date(v.ends_at).toISOString() };
    try {
      v.id ? await this.api.put(`/on-call/${v.id}`, body) : await this.api.post('/on-call', body);
      this.m.set(null);
      this.toast.show('Planning mis à jour.');
      this.load();
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
  async remove(s: any): Promise<void> {
    if (!confirm('Supprimer cette période d\'astreinte ?')) return;
    try { await this.api.delete(`/on-call/${s.id}`); this.load(); } catch (e) { this.toast.error(errorMessage(e)); }
  }
}
