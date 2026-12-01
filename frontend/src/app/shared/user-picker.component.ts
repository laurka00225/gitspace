import { ChangeDetectionStrategy, Component, inject, input, model, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../core/api.service';
import { IconComponent } from './icon.component';

/** Recherche d'un utilisateur dans l'annuaire. */
@Component({
  selector: 'app-user-picker',
  imports: [FormsModule, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="picker">
      @if (selected(); as s) {
        <div class="sel"><app-icon name="user" [size]="15" /><span><strong>{{ s.name }}</strong><small>{{ s.department?.name || s.email }}</small></span>
          <button type="button" class="btn ghost sm icon" (click)="clear()" aria-label="Retirer"><app-icon name="x" [size]="14" /></button></div>
      } @else {
        <input class="input" [placeholder]="placeholder()" [(ngModel)]="q" (ngModelChange)="search()" (focus)="search()" />
        @if (results().length) {
          <div class="drop">
            @for (u of results(); track u.id) {
              <button type="button" (mousedown)="pick(u)"><strong>{{ u.name }}</strong><small>{{ u.username }} · {{ u.department?.name ?? u.email }}</small></button>
            }
          </div>
        }
      }
    </div>`,
  styles: [`
    .picker{position:relative}
    .sel{display:flex;align-items:center;gap:8px;min-height:38px;padding:4px 6px 4px 12px;border:1px solid var(--border-strong);border-radius:var(--radius-sm);background:var(--primary-50)}
    .sel span{flex:1;display:flex;flex-direction:column;line-height:1.2}.sel small{color:var(--text-3);font-size:12px}
    .drop{position:absolute;left:0;right:0;top:calc(100% + 4px);background: var(--surface);border:1px solid var(--border);border-radius:10px;box-shadow:var(--shadow-lg);z-index:30;max-height:260px;overflow:auto}
    .drop button{display:flex;flex-direction:column;width:100%;text-align:left;padding:8px 12px;border:0;background:none;font:inherit;cursor:pointer}
    .drop button:hover{background:var(--surface-2)}.drop small{color:var(--text-3)}
  `],
})
export class UserPickerComponent {
  private api = inject(ApiService);
  readonly value = model<number | null | undefined>(null);
  readonly placeholder = input('Rechercher par nom ou identifiant…');
  readonly allowAll = input(false);
  readonly results = signal<any[]>([]);
  readonly selected = signal<any>(null);
  q = '';
  private t: any;

  search(): void {
    clearTimeout(this.t);
    if (this.q.trim().length < 2) { this.results.set([]); return; }
    this.t = setTimeout(async () => {
      try { this.results.set(await this.api.get('/users/search', { q: this.q.trim() })); } catch { this.results.set([]); }
    }, 250);
  }
  pick(u: any): void { this.selected.set(u); this.value.set(u.id); this.results.set([]); this.q = ''; }
  clear(): void { this.selected.set(null); this.value.set(null); }
}
