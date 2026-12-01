import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { ApiService } from './api.service';
import { Role, User } from './models';

const TOKEN_KEY = 'syshelpdesk.token';

@Injectable({ providedIn: 'root' })
export class AuthService {
  private api = inject(ApiService);
  private router = inject(Router);

  readonly user = signal<User | null>(null);
  readonly token = signal<string | null>(localStorage.getItem(TOKEN_KEY));
  readonly isAgent = computed(() => !!this.user()?.is_agent);

  hasRole(...roles: Role[]): boolean {
    const u = this.user();
    return !!u && roles.some((r) => u.roles.includes(r));
  }

  async login(login: string, password: string): Promise<void> {
    const res = await this.api.post<{ token: string; user: User }>('/auth/login', { login, password });
    localStorage.setItem(TOKEN_KEY, res.token);
    this.token.set(res.token);
    this.user.set(res.user);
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

  async logout(): Promise<void> {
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
