import { ChangeDetectionStrategy, Component, Pipe, PipeTransform, computed, input, output } from '@angular/core';
import { IconComponent } from './icon.component';
import { Sla } from '../core/models';

/** Durée en minutes → « 2 h 05 », « 3 j 4 h » (jours ouvrés de 10 h si ouvré). */
@Pipe({ name: 'duration' })
export class DurationPipe implements PipeTransform {
  transform(min: number | null | undefined, business = false): string {
    if (min === null || min === undefined) return '—';
    const neg = min < 0;
    let m = Math.abs(Math.round(min));
    const dayLen = business ? 600 : 1440;
    const d = Math.floor(m / dayLen);
    m -= d * dayLen;
    const h = Math.floor(m / 60);
    const mm = m % 60;
    let s = '';
    if (d) s += `${d} j${business ? ' ouvr.' : ''} `;
    if (d) { if (h) s += `${h} h`; }
    else s += h ? `${h} h ${String(mm).padStart(2, '0')}` : `${mm} min`;
    return (neg ? '− ' : '') + s.trim();
  }
}

/** « il y a 5 min », « dans 2 h ». */
@Pipe({ name: 'ago' })
export class AgoPipe implements PipeTransform {
  transform(v: string | Date | null | undefined): string {
    if (!v) return '—';
    const diff = (new Date(v).getTime() - Date.now()) / 60000;
    const a = Math.abs(diff);
    const txt = a < 1 ? "à l'instant" : a < 60 ? `${Math.round(a)} min` : a < 1440 ? `${Math.round(a / 60)} h` : `${Math.round(a / 1440)} j`;
    if (a < 1) return txt;
    return diff < 0 ? `il y a ${txt}` : `dans ${txt}`;
  }
}

const STATUS_KIND: Record<string, string> = {
  nouveau: 'info', qualifie: 'primary', attente_validation: 'violet', pris_en_charge: 'primary', en_cours: 'primary',
  attente_demandeur: 'warn', attente_fournisseur: 'warn', contourne: 'info', resolu: 'ok', clos: '', refuse: 'danger', reoriente: '', annule: '',
};

@Component({
  selector: 'app-status',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<span class="badge {{ kind() }}"><span class="dot"></span>{{ label() }}</span>`,
})
export class StatusBadgeComponent {
  readonly status = input.required<string>();
  readonly label = input<string>('');
  readonly kind = computed(() => STATUS_KIND[this.status()] ?? '');
}

@Component({
  selector: 'app-prio',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<span class="prio {{ value() || 'none' }}" [attr.title]="title()">{{ value() || '—' }}</span>`,
})
export class PriorityBadgeComponent {
  readonly value = input<string | null>(null);
  readonly title = computed(() => ({ P1: 'Critique', P2: 'Haute', P3: 'Moyenne', P4: 'Basse' } as any)[this.value() ?? ''] ?? 'Non priorisé');
}

@Component({
  selector: 'app-sla',
  imports: [DurationPipe, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @switch (sla().state) {
      @case ('suspendu') { <span class="badge warn"><app-icon name="pause" [size]="12" />Suspendu</span> }
      @case ('validation') { <span class="badge violet"><app-icon name="clock" [size]="12" />Validation</span> }
      @case ('termine') {
        @if (sla().met === true) { <span class="badge ok"><app-icon name="check" [size]="12" />Dans les délais</span> }
        @else if (sla().met === false) { <span class="badge danger">Hors délai</span> }
        @else { <span class="faint">—</span> }
      }
      @case ('sans_delai') { <span class="faint">—</span> }
      @default {
        <div class="sla" [title]="sla().target + ' : ' + (sla().percent ?? 0) + ' % consommé'">
          <span class="badge {{ cls() }}">
            @if (sla().state === 'depasse') { <app-icon name="alert" [size]="12" />Dépassé {{ -(sla().remaining_minutes ?? 0) | duration }} }
            @else { <app-icon name="clock" [size]="12" />{{ sla().remaining_minutes ?? 0 | duration }} }
          </span>
          @if (!compact()) {
            <div class="progress {{ cls() === 'ok' ? '' : cls() }}"><span [style.width.%]="min(100, sla().percent ?? 0)"></span></div>
            <small>{{ sla().target }}</small>
          }
        </div>
      }
    }
  `,
  styles: [`.sla{display:flex;flex-direction:column;gap:4px;min-width:120px}.sla small{color:var(--text-3);font-size:11.5px}`],
})
export class SlaBadgeComponent {
  readonly sla = input.required<Sla>();
  readonly compact = input(false);
  readonly cls = computed(() => ({ ok: 'ok', risque: 'warn', depasse: 'danger' } as any)[this.sla().state] ?? '');
  min = Math.min;
}

/** Fenêtre modale simple. */
@Component({
  selector: 'app-modal',
  imports: [IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="modal-backdrop" (mousedown)="$event.target === $event.currentTarget && closed.emit()">
      <div class="modal" [class.lg]="large()" role="dialog" aria-modal="true">
        <div class="modal-head"><h2>{{ title() }}</h2><button class="btn ghost icon" (click)="closed.emit()" aria-label="Fermer"><app-icon name="x" /></button></div>
        <div class="modal-body"><ng-content /></div>
        <div class="modal-foot"><ng-content select="[foot]" /></div>
      </div>
    </div>
  `,
})
export class ModalComponent {
  readonly title = input('');
  readonly large = input(false);
  readonly closed = output<void>();
}

@Component({
  selector: 'app-empty',
  imports: [IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="empty"><div class="ic"><app-icon [name]="icon()" [size]="22" /></div><div>{{ text() }}</div><ng-content /></div>`,
})
export class EmptyComponent {
  readonly icon = input('inbox');
  readonly text = input('Aucun élément.');
}

export const UI = [DurationPipe, AgoPipe, StatusBadgeComponent, PriorityBadgeComponent, SlaBadgeComponent, ModalComponent, EmptyComponent, IconComponent];
