import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { FormField } from '../core/models';
import { LookupService } from '../core/ui.service';
import { UserPickerComponent } from './user-picker.component';

/** Formulaire spécifique d'une catégorie du catalogue (EF-41). */
@Component({
  selector: 'app-dynamic-fields',
  imports: [FormsModule, UserPickerComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="form-grid">
      @for (f of visible(); track f.name) {
        <div class="field" [class.full]="f.type === 'textarea' || f.type === 'checkbox'">
          @if (f.type !== 'checkbox') { <label [class.req]="f.required">{{ f.label }}</label> }
          @switch (f.type) {
            @case ('textarea') { <textarea class="input" rows="3" [(ngModel)]="model()[f.name]" [name]="f.name" (ngModelChange)="tick()"></textarea> }
            @case ('date') { <input class="input" type="date" [(ngModel)]="model()[f.name]" [name]="f.name" (ngModelChange)="tick()" /> }
            @case ('select') {
              <select class="input" [(ngModel)]="model()[f.name]" [name]="f.name" (ngModelChange)="tick()">
                <option [ngValue]="undefined">— Choisir —</option>
                @for (o of options(f); track o.value) { <option [ngValue]="o.value">{{ o.label }}</option> }
              </select>
            }
            @case ('checkbox') { <label class="check"><input type="checkbox" [(ngModel)]="model()[f.name]" [name]="f.name" (ngModelChange)="tick()" />{{ f.label }}</label> }
            @case ('user') { <app-user-picker [(value)]="model()[f.name]" (valueChange)="tick()" [allowAll]="true" /> }
            @case ('software') {
              <input class="input" [attr.list]="'sw-' + f.name" [(ngModel)]="model()[f.name]" [name]="f.name" (ngModelChange)="tick()" placeholder="Choisir dans le catalogue ou saisir" />
              <datalist [id]="'sw-' + f.name">@for (s of lookups.data()?.software; track s.id) { <option [value]="s.name">{{ s.version }}</option> }</datalist>
            }
            @default { <input class="input" [(ngModel)]="model()[f.name]" [name]="f.name" (ngModelChange)="tick()" /> }
          }
        </div>
      }
    </div>
  `,
})
export class DynamicFieldsComponent {
  lookups = inject(LookupService);
  readonly fields = input<FormField[] | null>([]);
  readonly model = input.required<Record<string, any>>();
  readonly agent = input(false);
  private version = signal(0);

  visible(): FormField[] {
    this.version();
    return (this.fields() ?? []).filter((f) => {
      if (f.agent_only && !this.agent()) return false;
      if (f.show_if) return Object.entries(f.show_if).every(([k, v]) => this.model()[k] === v);
      return true;
    });
  }

  options(f: FormField): { value: string; label: string }[] {
    const o = f.options ?? [];
    return Array.isArray(o) ? o.map((x) => ({ value: x, label: x })) : Object.entries(o).map(([value, label]) => ({ value, label }));
  }

  tick(): void { this.version.update((v) => v + 1); }

  /** Champs obligatoires manquants. */
  static missing(fields: FormField[] | null, model: Record<string, any>, agent: boolean): string[] {
    return (fields ?? []).filter((f) => f.required && (!f.agent_only || agent)
      && (!f.show_if || Object.entries(f.show_if).every(([k, v]) => model[k] === v))
      && (model[f.name] === undefined || model[f.name] === null || model[f.name] === '')).map((f) => f.label);
  }
}
