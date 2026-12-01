import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService, errorMessage } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { LookupService, ToastService } from '../core/ui.service';
import { UI } from '../shared/ui';

/** Réponses types (macros) : textes réutilisables insérés dans les réponses aux demandeurs. */
@Component({
  selector: 'app-canned',
  imports: [FormsModule, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="page">
    <div class="page-head">
      <div><h1>Réponses types</h1><div class="sub">Textes prêts à l'emploi, insérés en un clic dans le journal d'un ticket. Variables : {{ vars }}</div></div>
      <button class="btn primary" (click)="edit({ shared: true })"><app-icon name="plus" />Nouvelle réponse type</button>
    </div>
    <div class="grid cols-3">
      @for (c of items(); track c.id) {
        <div class="card cr">
          <div class="row between"><h3>{{ c.title }}</h3>
            @if (c.user_id === auth.user()?.id || auth.hasRole('responsable_systeme', 'admin')) {
              <div class="row"><button class="btn ghost sm icon" (click)="edit(c)"><app-icon name="edit" [size]="15" /></button><button class="btn ghost sm icon" (click)="remove(c)"><app-icon name="trash" [size]="15" /></button></div>
            }</div>
          <p class="pre muted body">{{ c.body }}</p>
          <div class="row faint"><span class="badge {{ c.shared ? 'info' : '' }}">{{ c.shared ? 'Partagée' : 'Personnelle' }}</span>{{ c.uses }} utilisation(s)@if (c.user) { · {{ c.user.name }} }</div>
        </div>
      } @empty { <div class="card" style="grid-column:1/-1"><app-empty icon="mail" text="Aucune réponse type." /></div> }
    </div>
  </div>
  @if (m()) {
    <app-modal [title]="m().id ? 'Modifier la réponse type' : 'Nouvelle réponse type'" [large]="true" (closed)="m.set(null)">
      <div class="field"><label class="req">Titre</label><input class="input" [(ngModel)]="m().title" /></div>
      <div class="field"><label class="req">Texte</label><textarea class="input" rows="9" [(ngModel)]="m().body"></textarea><span class="help">Variables : {{ vars }}</span></div>
      <div class="field"><label>Catégorie (facultatif)</label><select class="input" [(ngModel)]="m().category_id"><option [ngValue]="null">Toutes</option>@for (c of lk.data()?.categories; track c.id) { <option [ngValue]="c.id">{{ c.name }}</option> }</select></div>
      <label class="check"><input type="checkbox" [(ngModel)]="m().shared" />Partager avec tous les agents</label>
      <ng-container foot><button class="btn" (click)="m.set(null)">Annuler</button><button class="btn primary" [disabled]="!m().title || !m().body" (click)="save()">Enregistrer</button></ng-container>
    </app-modal>
  }`,
  styles: ['.cr{padding:16px 18px;display:flex;flex-direction:column;gap:8px}.body{display:-webkit-box;-webkit-line-clamp:5;-webkit-box-orient:vertical;overflow:hidden;font-size:13px;margin:0}'],
})
export class CannedComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  auth = inject(AuthService);
  lk = inject(LookupService);
  readonly items = signal<any[]>([]);
  readonly m = signal<any>(null);
  readonly vars = '{{demandeur}}, {{numero}}, {{titre}}, {{priorite}}, {{agent}}';

  ngOnInit(): void { this.lk.load(); this.load(); }
  async load(): Promise<void> { this.items.set(await this.api.get('/canned')); }
  edit(c: any): void { this.m.set({ category_id: null, ...c }); }
  async save(): Promise<void> {
    const v = this.m();
    try {
      v.id ? await this.api.put(`/canned/${v.id}`, v) : await this.api.post('/canned', v);
      this.m.set(null);
      this.toast.show('Réponse type enregistrée.');
      this.load();
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
  async remove(c: any): Promise<void> {
    if (!confirm(`Supprimer « ${c.title} » ?`)) return;
    try { await this.api.delete(`/canned/${c.id}`); this.load(); } catch (e) { this.toast.error(errorMessage(e)); }
  }
}
