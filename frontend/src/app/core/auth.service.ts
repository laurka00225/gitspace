import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { ApiService } from './api.service';
import { Role, User } from './models';
import { PlatformService, SysBiometric } from './platform.service';

const TOKEN_KEY = 'syshelpdesk.token';

/**
 * Session. Sur le web, le jeton est conservé dans le navigateur (12 h).
 * Dans l'application mobile, quand l'empreinte est activée, le jeton (30 jours) n'est conservé
 * que dans le stockage chiffré d'Android et n'est rendu qu'après une authentification biométrique.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private api = inject(ApiService);
  private router = inject(Router);
  private platform = inject(PlatformService);

  readonly user = signal<User | null>(null);
  readonly token = signal<string | null>(localStorage.getItem(TOKEN_KEY));
  readonly isAgent = computed(() => !!this.user()?.is_agent);
  readonly biometricEnrolled = signal(false);
  readonly biometricAvailable = signal(false);

  constructor() {
    if (this.platform.native) this.checkBiometric();
  }

  async checkBiometric(): Promise<void> {
    try {
      this.biometricAvailable.set((await SysBiometric.isAvailable()).available);
      this.biometricEnrolled.set((await SysBiometric.hasCredential()).enrolled);
    } catch { /* module natif absent (navigateur) */ }
  }

  hasRole(...roles: Role[]): boolean {
    const u = this.user();
    return !!u && roles.some((r) => u.roles.includes(r));
  }

  private setToken(token: string, persist: boolean): void {
    this.token.set(token);
    if (persist) localStorage.setItem(TOKEN_KEY, token);
    else localStorage.removeItem(TOKEN_KEY);
  }

  async login(login: string, password: string): Promise<void> {
    const body: any = { login, password };
    if (this.platform.native) body.device = this.platform.deviceName();
    const res = await this.api.post<{ token: string; user: User }>('/auth/login', body);
    this.setToken(res.token, !this.biometricEnrolled());
    this.user.set(res.user);
  }

  /** Active la connexion par empreinte : le jeton est chiffré sur l'appareil. */
  async enrollBiometric(): Promise<void> {
    const t = this.token();
    const u = this.user();
    if (!t || !u) return;
    await SysBiometric.enroll({ token: t, user: u.username, title: 'Activer la connexion par empreinte', subtitle: 'Confirmez avec votre empreinte ou votre visage' });
    localStorage.removeItem(TOKEN_KEY);
    this.biometricEnrolled.set(true);
  }

  async disableBiometric(): Promise<void> {
    await SysBiometric.clear();
    this.biometricEnrolled.set(false);
    if (this.token()) localStorage.setItem(TOKEN_KEY, this.token()!);
  }

  /** Connexion par empreinte / reconnaissance faciale. */
  async unlockWithBiometric(): Promise<boolean> {
    const r = await SysBiometric.unlock({ title: 'Connexion à SysHelpdesk', subtitle: 'Utilisez votre empreinte ou votre visage' });
    this.setToken(r.token, false);
    const u = await this.refresh();
    if (!u) {
      await SysBiometric.clear();
      this.biometricEnrolled.set(false);
      return false;
    }
    return true;
  }

  /** Recharge le profil (au démarrage ou après modification). */
  async refresh(): Promise<User | null> {
    if (!this.token()) return null;
    try {
      const u = await this.api.get<User>('/auth/me');
      this.user.set(u);
      return u;
    } catch {
      this.clear();
      return null;
    }
  }

  /** Verrouille l'application mobile (le jeton reste protégé par l'empreinte). */
  lock(): void {
    this.token.set(null);
    this.user.set(null);
    this.router.navigate(['/connexion']);
  }

  async logout(): Promise<void> {
    if (this.platform.native && this.biometricEnrolled()) {
      this.lock();
      return;
    }
    try { await this.api.post('/auth/logout'); } catch { /* jeton déjà expiré */ }
    this.clear();
    this.router.navigate(['/connexion']);
  }

  clear(): void {
    localStorage.removeItem(TOKEN_KEY);
    this.token.set(null);
    this.user.set(null);
  }
}
