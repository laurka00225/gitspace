import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../core/auth.service';
import { errorMessage } from '../core/api.service';
import { PlatformService } from '../core/platform.service';
import { IconComponent } from '../shared/icon.component';

@Component({
  selector: 'app-login',
  imports: [FormsModule, IconComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="wrap" [class.native]="platform.native">
    <section class="hero">
      <div class="brand"><span class="logo"><app-icon name="layers" [size]="22" /></span><strong>SysHelpdesk</strong></div>
      <div class="pitch">
        <h1>Incidents et demandes<br />du <span>Service Système</span></h1>
        <p>Une saisine, un ticket : suivez vos demandes, et les délais de traitement sont tenus automatiquement.</p>
        <ul>
          <li><app-icon name="zap" [size]="16" />Priorités calculées selon la matrice de la DSI</li>
          <li><app-icon name="clock" [size]="16" />Délais en heures ouvrées et escalades automatiques</li>
          <li><app-icon name="book" [size]="16" />Base de connaissances et auto-assistance</li>
        </ul>
      </div>
      <small>Direction Générale du Trésor et de la Comptabilité Publique (DGTCP) — Direction des Systèmes d'Information</small>
    </section>
    <section class="panel">
      @if (offerBiometric()) {
        <div class="card box center">
          <span class="fp"><app-icon name="fingerprint" [size]="40" /></span>
          <h2>Connexion par empreinte</h2>
          <p class="muted">Activez l'empreinte digitale ou la reconnaissance faciale pour vous connecter sans mot de passe pendant 30 jours. Votre session reste chiffrée sur ce téléphone.</p>
          <button class="btn primary block" (click)="enroll()" [disabled]="busy()">Activer</button>
          <button class="btn ghost block" (click)="continue()">Plus tard</button>
        </div>
      } @else {
        <form class="card box" (ngSubmit)="submit()">
          <div class="mobile-brand"><span class="logo"><app-icon name="layers" [size]="22" /></span><strong>SysHelpdesk</strong></div>
          <h2>Connexion</h2>
          <p class="muted">Utilisez votre identifiant Windows (Active Directory).</p>
          @if (error()) { <div class="alert danger"><app-icon name="alert" [size]="16" />{{ error() }}</div> }

          @if (platform.native && auth.biometricEnrolled()) {
            <button type="button" class="bio" (click)="unlock()" [disabled]="busy()">
              <app-icon name="fingerprint" [size]="34" /><span><strong>Se connecter avec l'empreinte</strong><small>ou la reconnaissance faciale</small></span>
            </button>
            <div class="or"><span>ou avec le mot de passe</span></div>
          }

          <div class="field"><label for="login">Identifiant</label>
            <input id="login" class="input" name="login" [(ngModel)]="login" autocomplete="username" autocapitalize="off" placeholder="prenom.nom" /></div>
          <div class="field"><label for="pwd">Mot de passe</label>
            <div class="pwd"><input id="pwd" class="input" [type]="show() ? 'text' : 'password'" name="password" [(ngModel)]="password" autocomplete="current-password" />
              <button type="button" class="btn ghost icon sm" (click)="show.set(!show())" [attr.aria-label]="show() ? 'Masquer' : 'Afficher'"><app-icon name="eye" [size]="16" /></button></div></div>
          <button class="btn primary block" [disabled]="busy() || !login || !password">{{ busy() ? 'Connexion…' : 'Se connecter' }}</button>

          @if (platform.native) {
            <button type="button" class="link" (click)="showServer.set(!showServer())"><app-icon name="server" [size]="14" />Serveur : {{ server || 'non configuré' }}</button>
            @if (showServer()) {
              <div class="field"><label>Adresse du serveur SysHelpdesk</label>
                <input class="input" name="server" [(ngModel)]="server" placeholder="http://helpdesk.dgtcp.local" inputmode="url" autocapitalize="off" />
                <span class="help">Adresse communiquée par le Service Système (réseau interne).</span>
                <button type="button" class="btn sm" (click)="saveServer()">Enregistrer</button></div>
            }
          }
          <p class="faint">En cas d'incident critique, appelez le numéro d'astreinte du Service Système.</p>
        </form>
      }
    </section>
  </div>`,
  styles: [`
    .wrap{min-height:100vh;display:grid;grid-template-columns:1.1fr 1fr;background:var(--bg)}
    .hero{position:relative;background:radial-gradient(circle at 15% 0%,rgba(77,147,61,.55) 0,transparent 55%),radial-gradient(circle at 100% 100%,rgba(244,122,36,.28) 0,transparent 45%),linear-gradient(160deg,#123A1C 0%,#0B2013 100%);color:#DDEBDD;padding:40px 56px;display:flex;flex-direction:column;justify-content:space-between}
    .hero::before{content:"";position:absolute;left:0;right:0;top:0;height:6px;background:linear-gradient(90deg,#F47A24 0 33.3%,#FFFFFF 33.3% 66.6%,#2E7D32 66.6% 100%)}
    .hero small{color:#9FC0A3!important}.hero h1 span{color:#F7A35C}
    .brand,.mobile-brand{display:flex;align-items:center;gap:12px;color:#fff;font-size:18px}
    .mobile-brand{display:none;color:var(--text);justify-content:center;margin-bottom:6px}
    .logo{width:40px;height:40px;border-radius:11px;background:linear-gradient(135deg,#F47A24,#2E7D32);display:flex;align-items:center;justify-content:center;color:#fff}
    .pitch h1{font-size:38px;color:#fff;line-height:1.15;margin-bottom:16px;letter-spacing:-.02em}
    .pitch p{font-size:16px;color:#C3D8C5;max-width:460px}
    .pitch ul{list-style:none;padding:0;margin:26px 0 0;display:flex;flex-direction:column;gap:12px}
    .pitch li{display:flex;gap:10px;align-items:center;color:#E5F1E4}.pitch li app-icon{color:#F7A35C}
    .hero small{color:#86A38B}
    .panel{display:flex;align-items:center;justify-content:center;padding:32px}
    .box{width:100%;max-width:400px;padding:32px;display:flex;flex-direction:column;gap:16px}
    .box.center{align-items:center;text-align:center}
    .fp{width:76px;height:76px;border-radius:50%;background:var(--primary-50);color:var(--primary);display:flex;align-items:center;justify-content:center}
    .bio{display:flex;align-items:center;gap:14px;padding:16px;border-radius:14px;border:1.5px solid var(--primary-100);background:var(--primary-50);color:var(--primary);font:inherit;cursor:pointer;text-align:left}
    .bio small{display:block;color:var(--text-2)}
    .or{display:flex;align-items:center;gap:10px;color:var(--text-3);font-size:12.5px}.or::before,.or::after{content:"";flex:1;height:1px;background:var(--border)}
    .pwd{display:flex;gap:6px;align-items:center}
    .link{border:0;background:none;color:var(--text-2);font:inherit;font-size:12.5px;display:inline-flex;gap:6px;align-items:center;cursor:pointer;align-self:flex-start;padding:0}
    @media(max-width:860px){.wrap{grid-template-columns:1fr}.hero{display:none}.mobile-brand{display:flex}}
    .native .panel{padding:20px 16px;align-items:flex-start;padding-top:12vh}
  `],
})
export class LoginComponent implements OnInit {
  auth = inject(AuthService);
  platform = inject(PlatformService);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  login = '';
  password = '';
  server = this.platform.server;
  readonly busy = signal(false);
  readonly error = signal('');
  readonly show = signal(false);
  readonly showServer = signal(this.platform.native && !this.platform.server);
  readonly offerBiometric = signal(false);

  async ngOnInit(): Promise<void> {
    if (this.platform.native) {
      await this.auth.checkBiometric();
      // Proposition immédiate de l'empreinte à l'ouverture de l'application
      if (this.auth.biometricEnrolled() && this.platform.server) this.unlock();
    }
  }

  saveServer(): void {
    this.platform.server = this.server;
    this.showServer.set(false);
  }

  async submit(): Promise<void> {
    if (this.platform.native && this.server !== this.platform.server) this.platform.server = this.server;
    this.busy.set(true);
    this.error.set('');
    try {
      await this.auth.login(this.login.trim(), this.password);
      if (this.platform.native && this.auth.biometricAvailable() && !this.auth.biometricEnrolled()) {
        this.offerBiometric.set(true);
      } else {
        this.continue();
      }
    } catch (e) {
      this.error.set(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }

  async unlock(): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      if (await this.auth.unlockWithBiometric()) this.continue();
      else this.error.set('Votre session a expiré : reconnectez-vous avec votre mot de passe.');
    } catch (e: any) {
      const msg = String(e?.message ?? '');
      if (!/annul|cancel/i.test(msg)) this.error.set(msg || 'Authentification biométrique impossible.');
    } finally {
      this.busy.set(false);
    }
  }

  async enroll(): Promise<void> {
    this.busy.set(true);
    try { await this.auth.enrollBiometric(); } catch { /* refus : on continue avec le mot de passe */ }
    this.busy.set(false);
    this.continue();
  }

  continue(): void {
    this.offerBiometric.set(false);
    this.router.navigateByUrl(this.route.snapshot.queryParamMap.get('retour') || '/');
  }
}
