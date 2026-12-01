import { Routes } from '@angular/router';
import { agentGuard, authGuard, roleGuard } from './core/guards';
import { ShellComponent } from './layout/shell.component';
import { LoginComponent } from './pages/login.component';

const AGENTS = ['agent_n1', 'technicien_n2', 'intervenant_n3', 'responsable_systeme', 'rssi', 'astreinte'] as const;

export const routes: Routes = [
  { path: 'connexion', component: LoginComponent, title: 'Connexion — SysHelpdesk' },
  {
    path: '',
    component: ShellComponent,
    canActivate: [authGuard],
    children: [
      { path: '', loadComponent: () => import('./pages/home.component').then((m) => m.HomeComponent), title: 'Accueil — SysHelpdesk' },
      { path: 'mes-tickets', loadComponent: () => import('./pages/tickets/ticket-list.component').then((m) => m.TicketListComponent), data: { mine: true }, title: 'Mes demandes' },
      { path: 'tickets', loadComponent: () => import('./pages/tickets/ticket-list.component').then((m) => m.TicketListComponent), canActivate: [roleGuard(...AGENTS, 'dsi', 'admin')], title: 'Tickets' },
      { path: 'tickets/nouveau', loadComponent: () => import('./pages/tickets/ticket-new.component').then((m) => m.TicketNewComponent), title: 'Nouvelle saisine' },
      { path: 'tickets/:id', loadComponent: () => import('./pages/tickets/ticket-detail.component').then((m) => m.TicketDetailComponent), title: 'Ticket' },
      { path: 'validations', loadComponent: () => import('./pages/approvals.component').then((m) => m.ApprovalsComponent), title: 'Validations' },
      { path: 'connaissances', loadComponent: () => import('./pages/kb/kb.components').then((m) => m.KbListComponent), title: 'Base de connaissances' },
      { path: 'connaissances/nouveau', loadComponent: () => import('./pages/kb/kb.components').then((m) => m.KbEditComponent), canActivate: [agentGuard] },
      { path: 'connaissances/:id', loadComponent: () => import('./pages/kb/kb.components').then((m) => m.KbViewComponent) },
      { path: 'connaissances/:id/modifier', loadComponent: () => import('./pages/kb/kb.components').then((m) => m.KbEditComponent), canActivate: [agentGuard] },
      { path: 'problemes', loadComponent: () => import('./pages/problems/problems.components').then((m) => m.ProblemsComponent), canActivate: [roleGuard(...AGENTS, 'dsi')], title: 'Problèmes' },
      { path: 'problemes/:id', loadComponent: () => import('./pages/problems/problems.components').then((m) => m.ProblemDetailComponent), canActivate: [roleGuard(...AGENTS, 'dsi')] },
      { path: 'rapports', loadComponent: () => import('./pages/problems/reports.components').then((m) => m.ReportsComponent), canActivate: [roleGuard(...AGENTS, 'dsi')], title: "Rapports d'incident" },
      { path: 'rapports/:id', loadComponent: () => import('./pages/problems/reports.components').then((m) => m.ReportEditComponent), canActivate: [roleGuard(...AGENTS, 'dsi')] },
      { path: 'astreinte', loadComponent: () => import('./pages/oncall.component').then((m) => m.OnCallComponent), canActivate: [roleGuard(...AGENTS, 'admin', 'dsi')], title: 'Astreinte' },
      { path: 'indicateurs', loadComponent: () => import('./pages/kpi.component').then((m) => m.KpiComponent), canActivate: [roleGuard('responsable_systeme', 'dsi', 'admin', 'rssi', 'agent_n1', 'technicien_n2')], title: 'Indicateurs' },
      { path: 'admin', loadComponent: () => import('./pages/admin/admin.component').then((m) => m.AdminComponent), canActivate: [roleGuard('admin', 'responsable_systeme')], title: 'Administration' },
      { path: 'reponses-types', loadComponent: () => import('./pages/canned.component').then((m) => m.CannedComponent), canActivate: [agentGuard], title: 'Réponses types' },
      { path: 'profil', loadComponent: () => import('./pages/profile.component').then((m) => m.ProfileComponent), title: 'Mon profil' },
      { path: 'acces-refuse', loadComponent: () => import('./pages/profile.component').then((m) => m.ForbiddenComponent) },
    ],
  },
  { path: '**', redirectTo: '' },
];
