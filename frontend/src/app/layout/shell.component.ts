import { ChangeDetectionStrategy, Component, HostListener, OnDestroy, OnInit, computed, inject, signal } from '@angular/core';
import { Router, RouterLink, RouterLinkActive, RouterOutlet, NavigationEnd } from '@angular/router';
import { AuthService } from '../core/auth.service';
import { ToastService } from '../core/ui.service';
import { NotificationsService } from '../core/notifications.service';
import { PlatformService } from '../core/platform.service';
import { Role } from '../core/models';
import { IconComponent } from '../shared/icon.component';
import { AgoPipe } from '../shared/ui';
import { CommandPaletteComponent } from './command-palette.component';

interface NavItem { label: string; icon: string; link: string; query?: any; roles?: Role[]; agent?: boolean; exact?: boolean; badge?: () => number; }

@Component({
  selector: 'app-shell',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, IconComponent, AgoPipe, CommandPaletteComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './shell.component.html',
  styleUrl: './shell.component.scss',
})
export class ShellComponent implements OnInit, OnDestroy {
  auth = inject(AuthService);
  private router = inject(Router);
  toasts = inject(ToastService);
  notif = inject(NotificationsService);
  platform = inject(PlatformService);

  readonly menuOpen = signal(false);
  readonly bellOpen = signal(false);
  readonly userOpen = signal(false);
  readonly palette = signal(false);
  readonly isMac = /Mac/.test(navigator.platform);

  private readonly all: NavItem[] = [
    { label: 'Accueil', icon: 'home', link: '/', exact: true },
    { label: 'Nouvelle saisine', icon: 'plus', link: '/tickets/nouveau', roles: ['demandeur'] },
    { label: 'Mes demandes', icon: 'inbox', link: '/mes-tickets' },
    { label: 'Tickets', icon: 'ticket', link: '/tickets', agent: true, exact: true },
    { label: 'Validations', icon: 'checkCircle', link: '/validations', roles: ['valideur', 'responsable_systeme'] },
    { label: 'Base de connaissances', icon: 'book', link: '/connaissances' },
    { label: 'Réponses types', icon: 'mail', link: '/reponses-types', agent: true },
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
      if (i.link === '/reponses-types' && !u.is_agent) return false;
      if (i.agent && !u.is_agent && !readOnly) return false;
      if (i.roles && !i.roles.some((r) => u.roles.includes(r))) return false;
      return true;
    });
  });

  /** Barre de navigation basse de l'application mobile. */
  readonly tabs = computed(() => {
    const agent = this.auth.isAgent();
    return [
      { label: 'Accueil', icon: 'home', link: '/', exact: true },
      agent ? { label: 'Tickets', icon: 'ticket', link: '/tickets', exact: true } : { label: 'Mes demandes', icon: 'inbox', link: '/mes-tickets', exact: true },
      { label: 'Saisir', icon: 'plus', link: '/tickets/nouveau', exact: true, main: true },
      { label: 'Aide', icon: 'book', link: '/connaissances', exact: false },
      { label: 'Profil', icon: 'user', link: '/profil', exact: true },
    ];
  });

  readonly initials = computed(() => (this.auth.user()?.name ?? '?').split(/\s+/).map((p) => p[0]).slice(0, 2).join('').toUpperCase());

  ngOnInit(): void {
    this.notif.start();
    this.router.events.subscribe((e) => { if (e instanceof NavigationEnd) { this.menuOpen.set(false); this.bellOpen.set(false); this.userOpen.set(false); } });
  }
  ngOnDestroy(): void { this.notif.stop(); }

  @HostListener('document:keydown', ['$event'])
  shortcut(e: KeyboardEvent): void {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); this.palette.set(!this.palette()); }
  }

  async openNotification(n: any): Promise<void> {
    this.bellOpen.set(false);
    if (!n.read) await this.notif.read(n.id);
    if (n.ticket_id) this.router.navigate(['/tickets', n.ticket_id]);
  }
}
