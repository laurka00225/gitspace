import { ChangeDetectionStrategy, Component, computed, inject, input, model } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { LookupService } from '../core/ui.service';
import { PriorityBadgeComponent } from './ui';
import { IconComponent } from './icon.component';

/**
 * Saisie impact × gravité avec aide contextuelle et calcul de la priorité (EF-20, EF-21, EF-24, RG-02).
 */
@Component({
  selector: 'app-priority-picker',
  imports: [FormsModule, PriorityBadgeComponent, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="pp">
    <div class="axis">
      <span class="label req">Impact</span>
      <div class="opts">
        @for (i of lk.data()?.impacts; track i.code) {
          <button type="button" class="opt" [class.on]="impact() === i.code" (click)="impact.set(i.code)" [title]="i.help">
            <strong>{{ i.code }} · {{ i.label }}</strong><small>{{ i.help }}</small></button>
        }
      </div>
      <label class="check"><input type="checkbox" [ngModel]="doubtImpact()" (ngModelChange)="doubtImpact.set($event)" />Doute entre deux niveaux (retenir le plus élevé)</label>
    </div>
    <div class="axis">
      <span class="label req">Gravité</span>
      <div class="opts">
        @for (g of lk.data()?.gravities; track g.code) {
          <button type="button" class="opt" [class.on]="gravity() === g.code" (click)="gravity.set(g.code)" [title]="g.help"
            [disabled]="security() && g.code > 2 && false">
            <strong>{{ g.code }} · {{ g.label }}</strong><small>{{ g.help }}</small></button>
        }
      </div>
      <label class="check"><input type="checkbox" [ngModel]="doubtGravity()" (ngModelChange)="doubtGravity.set($event)" />Doute entre deux niveaux (retenir le plus élevé)</label>
    </div>
    @if (security()) {
      <div class="alert danger"><app-icon name="shield" [size]="16" />
        <div><strong>Incident de sécurité :</strong> gravité au minimum « Élevé », le RSSI est alerté immédiatement.
          <label class="check mt-s"><input type="checkbox" [ngModel]="spread()" (ngModelChange)="spread.set($event)" />Propagation ou exfiltration de données constatée (gravité Critique)</label></div></div>
    }
    <div class="result">
      <span>Priorité calculée</span>
      <app-prio [value]="result()?.priority ?? null" />
      @if (result(); as c) {
        @if (c.gravity !== gravity()) { <small class="faint">gravité retenue : {{ c.gravity }}</small> }
        @if (c.priority === 'P1') { <span class="badge danger">Alerte immédiate du Responsable Système</span> }
      }
      <span class="spacer"></span><small class="faint">Matrice {{ lk.data()?.matrix_reference }}</small>
    </div>
  </div>`,
  styles: [`
    .pp{display:flex;flex-direction:column;gap:14px}
    .axis{display:flex;flex-direction:column;gap:8px}
    .opts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}
    @media(max-width:760px){.opts{grid-template-columns:1fr 1fr}}
    .opt{display:flex;flex-direction:column;gap:2px;text-align:left;padding:10px 12px;border:1px solid var(--border-strong);border-radius:10px;background: var(--surface);cursor:pointer;font:inherit;color:var(--text)}
    .opt small{color:var(--text-3);font-size:11.5px;line-height:1.3}
    .opt.on{border-color:var(--primary);background:var(--primary-50);box-shadow:0 0 0 2px var(--primary-100)}
    .result{display:flex;align-items:center;gap:10px;padding:12px 14px;border-radius:10px;background:var(--surface-2);border:1px dashed var(--border-strong);flex-wrap:wrap}
    .result>span:first-child{font-weight:600}
    .mt-s{margin-top:6px}
  `],
})
export class PriorityPickerComponent {
  lk = inject(LookupService);
  readonly impact = model<string | null>(null);
  readonly gravity = model<number | null>(null);
  readonly doubtImpact = model(false);
  readonly doubtGravity = model(false);
  readonly spread = model(false);
  readonly security = input(false);

  readonly result = computed(() => {
    let i = this.impact();
    let g = this.gravity();
    if (!i || !g) return null;
    if (this.doubtImpact()) i = String.fromCharCode(Math.max(65, i.charCodeAt(0) - 1));
    if (this.doubtGravity()) g = Math.max(1, g - 1);
    if (this.security()) g = this.spread() ? 1 : Math.min(g, 2);
    const p = this.lk.data()?.matrix?.find((m) => m.impact === i && m.gravity === g)?.priority ?? null;
    return { priority: p, gravity: g };
  });
}
