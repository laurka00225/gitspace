import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../core/auth.service';
import { errorMessage } from '../core/api.service';
import { IconComponent } from '../shared/icon.component';

@Component({
  selector: 'app-login',
  imports: [FormsModule, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="wrap">
    <section class="hero">
      <div class="brand"><span class="logo"><app-icon name="layers" [size]="22" /></span><strong>SysHelpdesk</strong></div>
      <div class="pitch">
        <h1>Incidents et demandes<br />du Service Système</h1>
        <p>Une saisine, un ticket : suivez vos demandes, et les délais de traitement sont tenus automatiquement.</p>
        <ul>
          <li><app-icon name="zap" [size]="16" />Priorités calculées selon la matrice de la DSI</li>
          <li><app-icon name="clock" [size]="16" />Délais en heures ouvrées et escalades automatiques</li>
          <li><app-icon name="book" [size]="16" />Base de connaissances et auto-assistance</li>
        </ul>
      </div>
      <small>DGTCP — Direction des Systèmes d'Information</small>
    </section>
    <section class="panel">
      <form class="card" (ngSubmit)="submit()">
        <h2>Connexion</h2>
        <p class="muted">Utilisez votre identifiant Windows (Active Directory).</p>
        @if (error()) { <div class="alert danger"><app-icon name="alert" [size]="16" />{{ error() }}</div> }
        <div class="field"><label for="login">Identifiant</label>
          <input id="login" class="input" name="login" [(ngModel)]="login" autocomplete="username" required autofocus placeholder="prenom.nom" /></div>
        <div class="field"><label for="pwd">Mot de passe</label>
          <input id="pwd" class="input" type="password" name="password" [(ngModel)]="password" autocomplete="current-password" required /></div>
        <button class="btn primary block" [disabled]="busy() || !login || !password">{{ busy() ? 'Connexion…' : 'Se connecter' }}</button>
        <p class="faint">En cas d'incident critique, appelez le numéro d'astreinte du Service Système.</p>
      </form>
    </section>
  </div>`,
  styles: [`
    .wrap{min-height:100vh;display:grid;grid-template-columns:1.1fr 1fr}
    .hero{background:radial-gradient(circle at 20% 10%,#2a4fb8 0,transparent 55%),radial-gradient(circle at 90% 80%,#5b3fc4 0,transparent 50%),#0b1430;color:#dbe3f7;padding:40px 56px;display:flex;flex-direction:column;justify-content:space-between}
    .brand{display:flex;align-items:center;gap:12px;color:#fff;font-size:18px}
    .logo{width:40px;height:40px;border-radius:11px;background:linear-gradient(135deg,#3b6cf6,#6d4ed6);display:flex;align-items:center;justify-content:center;color:#fff}
    .pitch h1{font-size:38px;color:#fff;line-height:1.15;margin-bottom:16px;letter-spacing:-.02em}
    .pitch p{font-size:16px;color:#b9c5e4;max-width:460px}
    .pitch ul{list-style:none;padding:0;margin:26px 0 0;display:flex;flex-direction:column;gap:12px}
    .pitch li{display:flex;gap:10px;align-items:center;color:#e3e9fa}
    .pitch li app-icon{color:#8fb0ff}
    .hero small{color:#7f8cab}
    .panel{display:flex;align-items:center;justify-content:center;padding:32px}
    form{width:100%;max-width:400px;padding:32px;display:flex;flex-direction:column;gap:16px}
    @media(max-width:860px){.wrap{grid-template-columns:1fr}.hero{display:none}}
  `],
})
export class LoginComponent {
  private auth = inject(AuthService);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  login = '';
  password = '';
  readonly busy = signal(false);
  readonly error = signal('');

  async submit(): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      await this.auth.login(this.login.trim(), this.password);
      this.router.navigateByUrl(this.route.snapshot.queryParamMap.get('retour') || '/');
    } catch (e) {
      this.error.set(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }
}
