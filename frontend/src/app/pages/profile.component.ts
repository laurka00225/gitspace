import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { ApiService, errorMessage } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/ui.service';
import { UI } from '../shared/ui';
import { UserPickerComponent } from '../shared/user-picker.component';

@Component({
  selector: 'app-profile',
  imports: [FormsModule, UserPickerComponent, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  @if (auth.user(); as u) {
  <div class="page narrow">
    <div class="page-head"><h1>Mon profil</h1></div>
    <div class="card card-body">
      <dl class="kv">
        <dt>Nom</dt><dd>{{ u.name }}</dd><dt>Identifiant</dt><dd>{{ u.username }}</dd><dt>Courriel</dt><dd>{{ u.email }}</dd>
        <dt>Service</dt><dd>{{ u.department?.name ?? '—' }} {{ u.department?.direction ? '— ' + u.department?.direction : '' }}</dd>
        <dt>Responsable</dt><dd>{{ u.manager?.name ?? '—' }}</dd>
        <dt>Profils</dt><dd><div class="chips">@for (r of u.role_labels; track r) { <span class="badge primary">{{ r }}</span> }</div></dd>
        @if (u.groups.length) { <dt>Groupes</dt><dd>@for (g of u.groups; track g.id) { {{ g.name }}<br /> }</dd> }
      </dl>
    </div>
    <div class="card card-body mt form-grid">
      <div class="field"><label>Téléphone</label><input class="input" [(ngModel)]="phone" /></div>
      <div class="field"><label>Délégation de mes validations (absence)</label>
        @if (u.delegate) { <div class="row"><span class="badge violet">{{ u.delegate.name }}</span><button class="btn ghost sm" (click)="delegate = null; clearDelegate = true">Retirer</button></div> }
        <app-user-picker [(value)]="delegate" placeholder="Choisir un délégué…" /></div>
      @if (u.is_local) {
        <div class="field"><label>Mot de passe actuel</label><input class="input" type="password" [(ngModel)]="current" autocomplete="current-password" /></div>
        <div class="field"><label>Nouveau mot de passe (10 caractères min.)</label><input class="input" type="password" [(ngModel)]="pwd" autocomplete="new-password" /></div>
        <div class="field"><label>Confirmation</label><input class="input" type="password" [(ngModel)]="pwd2" autocomplete="new-password" /></div>
      } @else { <p class="faint full">Votre mot de passe est celui de votre compte Windows (Active Directory).</p> }
      <div class="full row" style="justify-content:flex-end"><button class="btn primary" (click)="save()">Enregistrer</button></div>
    </div>
  </div>
  }`,
  styles: ['.narrow{max-width:860px}'],
})
export class ProfileComponent {
  auth = inject(AuthService);
  private api = inject(ApiService);
  private toast = inject(ToastService);
  phone = this.auth.user()?.phone ?? '';
  delegate: number | null = null;
  clearDelegate = false;
  current = '';
  pwd = '';
  pwd2 = '';

  async save(): Promise<void> {
    const body: any = { phone: this.phone };
    if (this.delegate || this.clearDelegate) body.delegate_id = this.delegate;
    if (this.pwd) Object.assign(body, { current_password: this.current, password: this.pwd, password_confirmation: this.pwd2 });
    try {
      this.auth.user.set(await this.api.put('/auth/profile', body));
      this.current = this.pwd = this.pwd2 = '';
      this.clearDelegate = false;
      this.toast.show('Profil enregistré.');
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
}

@Component({
  selector: 'app-forbidden',
  imports: [RouterLink, ...UI],
  template: `<div class="page"><div class="card"><app-empty icon="lock" text="Cette page n'est pas accessible avec votre profil."><div class="mt"><a class="btn" routerLink="/">Retour à l'accueil</a></div></app-empty></div></div>`,
})
export class ForbiddenComponent {}
