import { ChangeDetectionStrategy, ChangeDetectorRef, Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { DatePipe, JsonPipe, KeyValuePipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { APPROVAL_LABELS } from '../../core/models';
import { UI } from '../../shared/ui';

interface Col { key: string; label: string; type?: 'text' | 'bool' | 'number' | 'select' | 'date' | 'textarea' | 'json' | 'datetime'; options?: any[]; list?: boolean; }

const RESOURCES: Record<string, { label: string; cols: Col[] }> = {
  categories: { label: 'Catégories', cols: [
    { key: 'code', label: 'Code', list: true }, { key: 'name', label: 'Libellé', list: true }, { key: 'is_security', label: 'Sécurité', type: 'bool', list: true },
    { key: 'default_group_id', label: 'Groupe par défaut', type: 'select' }, { key: 'sort', label: 'Ordre', type: 'number' }, { key: 'active', label: 'Actif', type: 'bool', list: true }] },
  catalog: { label: 'Catalogue des demandes', cols: [
    { key: 'code', label: 'Code', list: true }, { key: 'name', label: 'Libellé', list: true }, { key: 'examples', label: 'Exemples' },
    { key: 'ack_minutes', label: 'Prise en compte (min ouvrées)', type: 'number', list: true }, { key: 'realization_minutes', label: 'Réalisation (min ouvrées, vide = planning)', type: 'number', list: true },
    { key: 'approval', label: 'Validation préalable', type: 'select', list: true, options: Object.entries(APPROVAL_LABELS).map(([value, label]) => ({ value, label })) },
    { key: 'identity_check', label: 'Contrôle d\'identité', type: 'bool' }, { key: 'category_id', label: 'Catégorie', type: 'select' }, { key: 'default_group_id', label: 'Groupe par défaut', type: 'select' },
    { key: 'form_fields', label: 'Formulaire spécifique (JSON)', type: 'json' }, { key: 'sort', label: 'Ordre', type: 'number' }, { key: 'active', label: 'Actif', type: 'bool', list: true }] },
  groups: { label: 'Groupes de support', cols: [
    { key: 'name', label: 'Nom', list: true }, { key: 'level', label: 'Niveau', type: 'select', list: true, options: ['N1', 'N2', 'N3'].map((v) => ({ value: v, label: v })) },
    { key: 'email', label: 'Courriel' }, { key: 'active', label: 'Actif', type: 'bool', list: true }] },
  services: { label: 'Services informatiques', cols: [
    { key: 'name', label: 'Nom', list: true }, { key: 'category_id', label: 'Catégorie', type: 'select' }, { key: 'critical', label: 'Service critique', type: 'bool', list: true }, { key: 'active', label: 'Actif', type: 'bool', list: true }] },
  departments: { label: 'Directions et services', cols: [
    { key: 'name', label: 'Service', list: true }, { key: 'direction', label: 'Direction', list: true }, { key: 'site', label: 'Site', list: true }, { key: 'active', label: 'Actif', type: 'bool' }] },
  suppliers: { label: 'Fournisseurs', cols: [
    { key: 'name', label: 'Nom', list: true }, { key: 'contact', label: 'Contact', list: true }, { key: 'email', label: 'Courriel' }, { key: 'phone', label: 'Téléphone', list: true }, { key: 'contract', label: 'Contrat / garantie' }, { key: 'active', label: 'Actif', type: 'bool' }] },
  reasons: { label: 'Motifs et réorientations', cols: [
    { key: 'type', label: 'Type', type: 'select', list: true, options: [{ value: 'suspension', label: 'Suspension' }, { value: 'closure', label: 'Clôture' }, { value: 'cancellation', label: 'Annulation' }, { value: 'redirection', label: 'Réorientation (service)' }] },
    { key: 'label', label: 'Libellé', list: true }, { key: 'email', label: 'Courriel du service (réorientation)', list: true }, { key: 'active', label: 'Actif', type: 'bool' }] },
  software: { label: 'Logiciels autorisés', cols: [{ key: 'name', label: 'Logiciel', list: true }, { key: 'version', label: 'Version', list: true }, { key: 'publisher', label: 'Éditeur', list: true }, { key: 'active', label: 'Actif', type: 'bool', list: true }] },
  holidays: { label: 'Jours fériés', cols: [{ key: 'date', label: 'Date', type: 'date', list: true }, { key: 'label', label: 'Libellé', list: true }] },
  templates: { label: 'Modèles de messages', cols: [{ key: 'code', label: 'Code', list: true }, { key: 'label', label: 'Libellé', list: true }, { key: 'subject', label: 'Objet', list: true }, { key: 'body', label: 'Corps (variables : {{numero}}, {{titre}}, {{demandeur}}, {{technicien}}, {{priorite}}, {{echeance_resolution}}, {{url}}…)', type: 'textarea' }] },
  announcements: { label: 'Bandeau d\'information', cols: [
    { key: 'message', label: 'Message', list: true }, { key: 'level', label: 'Niveau', type: 'select', list: true, options: [{ value: 'info', label: 'Information' }, { value: 'warning', label: 'Avertissement' }, { value: 'critical', label: 'Incident majeur' }] },
    { key: 'ticket_id', label: 'Ticket lié (ID)', type: 'number' }, { key: 'starts_at', label: 'Début', type: 'datetime' }, { key: 'ends_at', label: 'Fin', type: 'datetime' }, { key: 'active', label: 'Actif', type: 'bool', list: true }] },
};

const SETTING_LABELS: Record<string, string> = {
  business_start: 'Début de journée ouvrée (HH:MM)', business_end: 'Fin de journée ouvrée (HH:MM)', business_days: 'Jours ouvrés (1 = lundi … 7 = dimanche)',
  business_day_minutes: 'Durée d\'un jour ouvré (min)', escalation_threshold: 'Seuil d\'escalade (% du délai de résolution)', qualification_minutes: 'Délai de qualification (min ouvrées)',
  acknowledgement_receipt_minutes: 'Délai d\'accusé de réception (min)', auto_close_resolved_minutes: 'Clôture tacite après résolution (min ouvrées)',
  requester_reminder_interval_minutes: 'Intervalle des relances du demandeur (min ouvrées)', requester_reminders_max: 'Nombre de relances avant clôture',
  requester_close_after_minutes: 'Clôture sans réponse après (min ouvrées)', approval_reminder_minutes: 'Relance du valideur après (min ouvrées)',
  reopen_window_days: 'Fenêtre de réouverture (jours)', incident_report_minutes: 'Délai du rapport d\'incident (min ouvrées)',
  p2_repeat_count: 'P2 répétés : nombre d\'incidents', p2_repeat_days: 'P2 répétés : période (jours)', matrix_reference: 'Référence de la matrice', matrix_version: 'Version de la matrice',
  on_call_phone: 'Numéro d\'astreinte affiché', service_email: 'Adresse courriel du service', monthly_report_day: 'Rapport mensuel à transmettre avant le (jour)',
  attachment_max_kb: 'Taille maximale des pièces jointes (Ko)', attachment_extensions: 'Extensions autorisées', audit_retention_days: 'Conservation du journal d\'audit (jours)',
};

@Component({
  selector: 'app-admin',
  imports: [FormsModule, DatePipe, JsonPipe, KeyValuePipe, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './admin.component.html',
  styleUrl: './admin.component.scss',
})
export class AdminComponent implements OnInit {
  private api = inject(ApiService);
  private toast = inject(ToastService);
  private cdr = inject(ChangeDetectorRef);
  auth = inject(AuthService);
  lk = inject(LookupService);

  readonly isAdmin = computed(() => this.auth.hasRole('admin'));
  readonly tab = signal<string>('');
  readonly rows = signal<any[]>([]);
  readonly editing = signal<any>(null);
  readonly users = signal<any>(null);
  readonly cfg = signal<any>(null);
  readonly audit = signal<any>(null);
  readonly outgoing = signal<any>(null);
  readonly groupsList = signal<any[]>([]);
  readonly departments = signal<any[]>([]);
  resources = RESOURCES;
  noSort = () => 0;
  impactLabel(i: string): string { return ({ A: 'Majeur', B: 'Significatif', C: 'Modéré', D: 'Négligeable' } as any)[i]; }
  settingLabels = SETTING_LABELS;
  resource = 'categories';
  userQ = '';
  jsonText = '';
  slaDate = new Date().toISOString().slice(0, 10);
  matrixEdit: Record<string, string> = {};

  readonly tabs = computed(() => this.isAdmin()
    ? [['users', 'Utilisateurs et rôles'], ['ref', 'Référentiels'], ['sla', 'Délais et matrice'], ['settings', 'Paramètres'], ['audit', 'Journal d\'audit'], ['outgoing', 'Messages envoyés']]
    : [['sla', 'Délais (SLA)'], ['ref', 'Bandeau d\'information']]);

  ngOnInit(): void {
    this.lk.load();
    if (!this.isAdmin()) this.resource = 'announcements';
    this.go(this.tabs()[0][0]);
  }

  go(t: string): void {
    this.tab.set(t);
    if (t === 'users') this.loadUsers();
    if (t === 'ref') this.loadResource();
    if (t === 'sla' || t === 'settings') this.loadSettings();
    if (t === 'audit') this.loadAudit();
    if (t === 'outgoing') this.api.get('/admin/outgoing').then((r) => this.outgoing.set(r));
  }

  // ---------------- Référentiels
  cols(): Col[] { return RESOURCES[this.resource].cols; }
  listCols(): Col[] { return this.cols().filter((c) => c.list); }
  async loadResource(): Promise<void> {
    this.rows.set(await this.api.get(`/admin/resource/${this.resource}`));
    if (this.isAdmin() && !this.groupsList().length) this.groupsList.set(await this.api.get('/admin/resource/groups'));
  }
  options(c: Col): any[] {
    if (c.options) return c.options;
    if (c.key === 'default_group_id') return this.groupsList().map((g) => ({ value: g.id, label: g.name }));
    if (c.key === 'category_id') return (this.lk.data()?.categories ?? []).map((g) => ({ value: g.id, label: g.name }));
    return [];
  }
  display(r: any, c: Col): string {
    const v = r[c.key];
    if (c.type === 'bool') return v ? 'Oui' : 'Non';
    if (c.type === 'select') return this.options(c).find((o) => o.value === v)?.label ?? (v ?? '—');
    if (c.type === 'date' && v) return String(v).slice(0, 10).split('-').reverse().join('/');
    return v ?? '—';
  }
  edit(r: any): void {
    const m: any = { ...r };
    for (const c of this.cols()) {
      if (c.type === 'bool' && m[c.key] === undefined) m[c.key] = true;
      if (c.type === 'datetime' && m[c.key]) m[c.key] = String(m[c.key]).slice(0, 16);
      if (c.type === 'date' && m[c.key]) m[c.key] = String(m[c.key]).slice(0, 10);
    }
    if (this.resource === 'groups') m.user_ids = (r.users ?? []).map((u: any) => u.id);
    this.jsonText = JSON.stringify(r.form_fields ?? [], null, 2);
    this.editing.set(m);
  }
  async saveRow(): Promise<void> {
    const m = { ...this.editing() };
    if (this.resource === 'catalog') {
      try { m.form_fields = JSON.parse(this.jsonText || '[]'); } catch { this.toast.error('Le formulaire JSON est invalide.'); return; }
    }
    for (const c of this.cols()) if (c.type === 'number' && m[c.key] === '') m[c.key] = null;
    try {
      m.id ? await this.api.put(`/admin/resource/${this.resource}/${m.id}`, m) : await this.api.post(`/admin/resource/${this.resource}`, m);
      this.editing.set(null);
      this.toast.show('Enregistré.');
      this.lk.load(true);
      this.loadResource();
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
  async removeRow(r: any): Promise<void> {
    if (!confirm('Supprimer cet élément ? (préférez la désactivation s\'il est déjà utilisé)')) return;
    try { await this.api.delete(`/admin/resource/${this.resource}/${r.id}`); this.loadResource(); } catch (e) { this.toast.error(errorMessage(e)); }
  }
  toggleMember(m: any, id: number): void {
    const s = new Set<number>(m.user_ids ?? []);
    s.has(id) ? s.delete(id) : s.add(id);
    m.user_ids = [...s];
  }

  // ---------------- Utilisateurs
  async loadUsers(): Promise<void> {
    this.users.set(await this.api.get('/admin/users', { q: this.userQ }));
    if (!this.groupsList().length) this.groupsList.set(await this.api.get('/admin/resource/groups'));
    if (!this.departments().length) this.departments.set(await this.api.get('/admin/resource/departments'));
  }
  editUser(u: any): void {
    this.editing.set({ ...u, roles: (u.roles ?? []).map((r: any) => r.code ?? r), group_ids: (u.groups ?? []).map((g: any) => g.id), password: '', is_local: u.is_local ?? true, active: u.active ?? true });
  }
  toggleIn(list: any[], v: any): any[] { return list.includes(v) ? list.filter((x) => x !== v) : [...list, v]; }
  async saveUser(): Promise<void> {
    const u = this.editing();
    try {
      u.id ? await this.api.put(`/admin/users/${u.id}`, u) : await this.api.post('/admin/users', u);
      this.editing.set(null);
      this.toast.show('Utilisateur enregistré.');
      this.loadUsers();
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
  async syncAd(): Promise<void> {
    try { const r = await this.api.post('/admin/users/sync-ad'); this.toast.show(r.message); this.loadUsers(); } catch (e) { this.toast.error(errorMessage(e)); }
  }
  roleEntries(): [string, string][] { return Object.entries(this.lk.data()?.roles ?? {}).filter(([k]) => k !== 'demandeur'); }

  // ---------------- Paramètres, délais, matrice
  async loadSettings(): Promise<void> {
    const c = await this.api.get('/admin/settings');
    this.cfg.set(c);
    this.matrixEdit = {};
    for (const m of c.matrix) this.matrixEdit[m.impact + m.gravity] = m.priority;
    this.cdr.markForCheck();
  }
  currentSla(): any[] {
    const seen = new Set<string>();
    return (this.cfg()?.sla ?? []).filter((p: any) => (seen.has(p.priority) ? false : (seen.add(p.priority), true))).sort((a: any, b: any) => a.priority.localeCompare(b.priority)).map((p: any) => ({ ...p }));
  }
  slaDraft: any[] | null = null;
  startSla(): void { this.slaDraft = this.currentSla(); }
  async saveSla(): Promise<void> {
    try {
      this.cfg.set(await this.api.put('/admin/sla', { effective_from: this.slaDate, policies: this.slaDraft }));
      this.slaDraft = null;
      this.toast.show('Nouveaux délais enregistrés (applicables aux tickets enregistrés à partir de la date d\'effet).');
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
  async saveMatrix(): Promise<void> {
    const matrix = Object.entries(this.matrixEdit).map(([k, priority]) => ({ impact: k[0], gravity: Number(k[1]), priority }));
    try {
      this.cfg.set(await this.api.put('/admin/matrix', { matrix, reference: this.cfg().settings.matrix_reference, version: this.cfg().settings.matrix_version }));
      this.lk.load(true);
      this.toast.show('Matrice enregistrée.');
    } catch (e) { this.toast.error(errorMessage(e)); }
  }
  settingKeys(): string[] { return Object.keys(this.cfg()?.settings ?? {}); }
  async saveSettings(): Promise<void> {
    try { this.cfg.set(await this.api.put('/admin/settings', { settings: this.cfg().settings })); this.toast.show('Paramètres enregistrés.'); }
    catch (e) { this.toast.error(errorMessage(e)); }
  }

  // ---------------- Audit
  auditQ = '';
  async loadAudit(page = 1): Promise<void> { this.audit.set(await this.api.get('/admin/audit', { action: this.auditQ, page })); }
}
