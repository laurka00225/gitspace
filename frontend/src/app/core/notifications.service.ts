import { Injectable, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { LocalNotifications } from '@capacitor/local-notifications';
import { PushNotifications } from '@capacitor/push-notifications';
import { App } from '@capacitor/app';
import { ApiService } from './api.service';
import { PlatformService, SysBiometric } from './platform.service';

/**
 * Centre de notifications : cloche, notifications du bureau (navigateur),
 * notifications locales et push (application Android).
 */
@Injectable({ providedIn: 'root' })
export class NotificationsService {
  private api = inject(ApiService);
  private router = inject(Router);
  private platform = inject(PlatformService);

  readonly items = signal<any[]>([]);
  readonly unread = signal(0);
  readonly desktopAllowed = signal(typeof Notification !== 'undefined' && Notification.permission === 'granted');
  private seen = new Set<string>();
  private first = true;
  private timer: any;
  private started = false;

  async start(): Promise<void> {
    if (this.started) return;
    this.started = true;
    this.first = true;
    this.seen.clear();
    await this.load();
    this.timer = setInterval(() => this.load(), 30000);
    if (this.platform.native) await this.setupNative();
  }

  stop(): void {
    clearInterval(this.timer);
    this.started = false;
  }

  async load(): Promise<void> {
    try {
      const r = await this.api.get('/notifications');
      const fresh = (r.items as any[]).filter((n) => !n.read && !this.seen.has(n.id));
      r.items.forEach((n: any) => this.seen.add(n.id));
      this.items.set(r.items);
      this.unread.set(r.unread);
      if (!this.first) fresh.slice(0, 3).forEach((n) => this.alert(n));
      this.first = false;
    } catch { /* silencieux */ }
  }

  /** Affiche une nouvelle notification hors de la cloche. */
  private async alert(n: any): Promise<void> {
    if (this.platform.native) {
      try {
        await LocalNotifications.schedule({ notifications: [{
          id: Math.floor(Math.random() * 2_000_000_000), title: n.title, body: n.message ?? '', channelId: 'syshelpdesk',
          extra: { ticket_id: n.ticket_id },
        }] });
      } catch { /* permission refusée */ }
    } else if (this.desktopAllowed() && document.visibilityState !== 'visible') {
      const notif = new Notification(n.title, { body: n.message ?? '', icon: '/favicon.svg', tag: n.id });
      notif.onclick = () => { window.focus(); if (n.ticket_id) this.router.navigate(['/tickets', n.ticket_id]); };
    }
  }

  async enableDesktop(): Promise<void> {
    if (typeof Notification === 'undefined') return;
    this.desktopAllowed.set((await Notification.requestPermission()) === 'granted');
  }

  async read(id?: string): Promise<void> {
    await this.api.post('/notifications/read', id ? { id } : {});
    await this.load();
  }

  /** Android : canal, permissions, push Firebase (si configuré) et retour au premier plan. */
  private async setupNative(): Promise<void> {
    try {
      await LocalNotifications.requestPermissions();
      await LocalNotifications.createChannel({ id: 'syshelpdesk', name: 'SysHelpdesk', description: 'Tickets et alertes', importance: 5, visibility: 1, vibration: true });
      LocalNotifications.addListener('localNotificationActionPerformed', (e) => {
        const id = e.notification.extra?.ticket_id;
        if (id) this.router.navigate(['/tickets', id]);
      });
    } catch { /* ignoré */ }

    let pushToken: string | null = null;
    try {
      if ((await SysBiometric.hasFirebase()).value) {
        const perm = await PushNotifications.requestPermissions();
        if (perm.receive === 'granted') {
          PushNotifications.addListener('registration', async (t) => {
            pushToken = t.value;
            await this.api.post('/devices', { push_token: t.value, platform: 'android', name: this.platform.deviceName() });
          });
          PushNotifications.addListener('pushNotificationActionPerformed', (a) => {
            const id = a.notification.data?.ticket_id;
            if (id) this.router.navigate(['/tickets', id]);
          });
          PushNotifications.addListener('pushNotificationReceived', () => this.load());
          await PushNotifications.register();
        }
      }
    } catch { /* Firebase absent */ }
    if (!pushToken) {
      try { await this.api.post('/devices', { platform: 'android', name: this.platform.deviceName() }); } catch { /* ignoré */ }
    }
    App.addListener('resume', () => this.load());
  }
}
