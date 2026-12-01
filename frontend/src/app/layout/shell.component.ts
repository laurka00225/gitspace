import { ChangeDetectionStrategy, Component, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { Router, RouterLink, RouterLinkActive, RouterOutlet, NavigationEnd } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { AuthService } from '../core/auth.service';
import { ApiService } from '../core/api.service';
import { ToastService } from '../core/ui.service';
import { Role } from '../core/models';
import { IconComponent } from '../shared/icon.component';
import { AgoPipe } from '../shared/ui';

interface NavItem { label: string; icon: string; link: string; query?: any; roles?: Role[]; agent?: boolean; exact?: boolean; }

@Component({
  selector: 'app-shell',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, IconComponent, AgoPipe, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './shell.component.html',
  styleUrl: './shell.component.scss',
})
export class ShellComponent implements OnInit, OnDestroy {
  auth = inject(AuthService);
  private api = inject(ApiService);
  private router = inject(Router);
  toasts = inject(ToastService);

  readonly menuOpen = signal(false);
  readonly bellOpen = signal(false);
  readonly userOpen = signal(false);
  readonly notifications = signal<any[]>([]);
  readonly unread = signal(0);
  search = '';
  private timer: any;

  private readonly all: NavItem[] = [
    { label: 'Accueil', icon: 'home', link: '/', exact: true },
    { label: 'Nouvelle saisine', icon: 'plus', link: '/tickets/nouveau', roles: ['demandeur'] },
    { label: 'Mes demandes', icon: 'inbox', link: '/mes-tickets' },
    { label: 'Tickets', icon: 'ticket', link: '/tickets', agent: true, exact: true },
    { label: 'Validations', icon: 'checkCircle', link: '/validations', roles: ['valideur', 'responsable_systeme'] },
    { label: 'Base de connaissances', icon: 'book', link: '/connaissances' },
    { label: 'Problèmes', icon: 'bug', link: '/problemes', roles: ['agent_n1', 'technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte', 'dsi'] },
    { label: "Rapports d'incident", icon: 'file', link: '/rapports', roles: ['agent_n1', 'technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte', 'dsi'] },
    { label: 'Astreinte', icon: 'calendar', link: '/astreinte', roles: ['agent_n1', 'technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte', 'admin', 'dsi'] },
    { label: 'Indicateurs', icon: 'chart', link: '/indicateurs', roles: ['responsable_systeme', 'dsi', 'admin', 'rssi', 'agent_n1', 'technicien_n2'] },
    { label: 'Administration', icon: 'settings', link: '/admin', roles: ['admin', 'responsable_systeme'] },
  ];

  readonly nav = computed(() => {
    const u = this.auth.user();
    if (!u) return [];
    const readOnly = (u.roles.includes('dsi') || u.roles.includes('admin')) && !u.is_agent;
    return this.all.filter((i) => {
      if (i.link === '/tickets/nouveau' && readOnly) return false;
      if (i.link === '/mes-tickets' && readOnly) return false;
      if (i.agent && !u.is_agent && !readOnly) return false;
      if (i.roles && !i.roles.some((r) => u.roles.includes(r))) return false;
      return true;
    });
  });

  readonly initials = computed(() => (this.auth.user()?.name ?? '?').split(/\s+/).map((p) => p[0]).slice(0, 2).join('').toUpperCase());

  ngOnInit(): void {
    this.loadNotifications();
    this.timer = setInterval(() => this.loadNotifications(), 60000);
    this.router.events.subscribe((e) => { if (e instanceof NavigationEnd) { this.menuOpen.set(false); this.bellOpen.set(false); this.userOpen.set(false); } });
  }
  ngOnDestroy(): void { clearInterval(this.timer); }

  async loadNotifications(): Promise<void> {
    try {
      const r = await this.api.get('/notifications');
      this.notifications.set(r.items);
      this.unread.set(r.unread);
    } catch { /* silencieux */ }
  }

  async openNotification(n: any): Promise<void> {
    this.bellOpen.set(false);
    if (!n.read) { await this.api.post('/notifications/read', { id: n.id }); this.loadNotifications(); }
    if (n.ticket_id) this.router.navigate(['/tickets', n.ticket_id]);
  }

  async readAll(): Promise<void> {
    await this.api.post('/notifications/read');
    this.loadNotifications();
  }

  doSearch(): void {
    const q = this.search.trim();
    if (!q) return;
    this.router.navigate([this.auth.isAgent() ? '/tickets' : '/mes-tickets'], { queryParams: { q } });
    this.search = '';
  }
}
