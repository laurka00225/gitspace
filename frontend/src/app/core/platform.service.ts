import { Injectable, signal } from '@angular/core';
import { Capacitor, registerPlugin } from '@capacitor/core';

/** Module natif Android (android/app/src/main/java/.../SysBiometricPlugin.java). */
export interface SysBiometricPlugin {
  isAvailable(): Promise<{ available: boolean; reason?: string; biometryType?: string }>;
  hasCredential(): Promise<{ enrolled: boolean; user?: string }>;
  enroll(opts: { token: string; user: string; title?: string; subtitle?: string }): Promise<void>;
  unlock(opts: { title?: string; subtitle?: string }): Promise<{ token: string; user: string }>;
  clear(): Promise<void>;
  hasFirebase(): Promise<{ value: boolean }>;
}

export const SysBiometric = registerPlugin<SysBiometricPlugin>('SysBiometric');

const SERVER_KEY = 'syshelpdesk.server';
const THEME_KEY = 'syshelpdesk.theme';

export const isNative = (): boolean => Capacitor.isNativePlatform();

/** Adresse de l'API : relative sur le web (même domaine), configurable dans l'application mobile. */
export function apiBase(): string {
  if (!isNative()) return '/api';
  const s = (localStorage.getItem(SERVER_KEY) ?? '').trim().replace(/\/+$/, '');
  return (s || 'http://10.0.2.2:8000') + '/api';
}

@Injectable({ providedIn: 'root' })
export class PlatformService {
  readonly native = isNative();
  readonly theme = signal<'light' | 'dark'>('light');

  constructor() {
    const saved = localStorage.getItem(THEME_KEY) as 'light' | 'dark' | null;
    const prefersDark = window.matchMedia?.('(prefers-color-scheme: dark)').matches;
    this.applyTheme(saved ?? (prefersDark ? 'dark' : 'light'));
    if (this.native) document.body.classList.add('native');
  }

  applyTheme(t: 'light' | 'dark'): void {
    this.theme.set(t);
    document.documentElement.setAttribute('data-theme', t);
    localStorage.setItem(THEME_KEY, t);
  }

  toggleTheme(): void { this.applyTheme(this.theme() === 'dark' ? 'light' : 'dark'); }

  get server(): string { return localStorage.getItem(SERVER_KEY) ?? ''; }
  set server(v: string) { localStorage.setItem(SERVER_KEY, v.trim().replace(/\/+$/, '')); }

  deviceName(): string {
    const m = /Android [\d.]+; ([^;)]+)/.exec(navigator.userAgent);
    return (m?.[1] ?? 'Android').trim().slice(0, 60);
  }
}
