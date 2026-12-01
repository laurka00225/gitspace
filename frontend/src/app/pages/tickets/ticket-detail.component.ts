import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { DatePipe, DecimalPipe } from '@angular/common';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { APPROVAL_LABELS, CHANNEL_LABELS } from '../../core/models';
import { UI } from '../../shared/ui';
import { PriorityPickerComponent } from '../../shared/priority-picker.component';
import { UserPickerComponent } from '../../shared/user-picker.component';
import { DynamicFieldsComponent } from '../../shared/dynamic-fields.component';

type Dialog = null | 'qualify' | 'prioritize' | 'assign' | 'escalate' | 'supplier' | 'suspend' | 'workaround' | 'resolve' | 'refuse_resolution'
  | 'reopen' | 'redirect' | 'cancel' | 'change_approver' | 'approve' | 'refuse_approval' | 'security' | 'link' | 'downtime' | 'article' | 'close';

@Component({
  selector: 'app-ticket-detail',
  imports: [FormsModule, RouterLink, DatePipe, DecimalPipe, PriorityPickerComponent, UserPickerComponent, DynamicFieldsComponent, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './ticket-detail.component.html',
  styleUrl: './ticket-detail.component.scss',
})
export class TicketDetailComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  router = inject(Router);
  private toast = inject(ToastService);
  auth = inject(AuthService);
  lk = inject(LookupService);

  readonly t = signal<any>(null);
  readonly tab = signal<'journal' | 'details' | 'suivi'>('journal');
  readonly dialog = signal<Dialog>(null);
  readonly busy = signal(false);
  readonly kb = signal<any[]>([]);
  readonly channels = CHANNEL_LABELS;
  readonly approvalLabels = APPROVAL_LABELS;

  // Rédaction du journal
  reply = '';
  replyPublic = signal(true);
  timeSpent: number | null = null;
  // Formulaire des fenêtres d'action
  m: any = {};
  impact = signal<string | null>(null);
  gravity = signal<number | null>(null);
  doubtImpact = signal(false);
  doubtGravity = signal(false);
  spread = signal(false);
  approverId = signal<number | null>(null);
  survey = { rating: 0, comment: '' };
  kbQuery = '';

  readonly can = computed(() => new Set<string>(this.t()?.abilities ?? []));
  readonly isAgent = computed(() => this.auth.isAgent());
  readonly isRequester = computed(() => [this.t()?.requester?.id, this.t()?.beneficiary?.id].includes(this.auth.user()?.id));
  securityCat(): boolean {
    const id = this.m.category_id ?? this.t()?.category?.id;
    return !!this.lk.data()?.categories.find((c) => c.id === Number(id))?.is_security;
  }
  groupUsers(): any[] { return this.lk.data()?.groups?.find((g) => g.id === Number(this.m.group_id))?.users ?? this.lk.data()?.agents ?? []; }
  selectedCatalog(): any { return this.lk.data()?.catalog.find((c) => c.id === Number(this.m.catalog_item_id)) ?? null; }
  readonly formFields = computed(() => {
    const t = this.t();
    if (!t?.form_data) return [];
    const fields = t.catalog_item?.form_fields ?? [];
    return Object.entries(t.form_data).map(([k, v]) => ({ label: fields.find((f: any) => f.name === k)?.label ?? k, value: typeof v === 'boolean' ? (v ? 'Oui' : 'Non') : v }));
  });
  readonly timeline = computed(() => (this.t()?.events ?? []).slice().reverse());
  readonly primaryAction = computed(() => {
    const c = this.can();
    for (const a of ['approve', 'qualify', 'take_charge', 'start', 'resume', 'resolve', 'accept', 'close']) {
      if (a === 'qualify' && this.t()?.status !== 'nouveau') continue;
      if (c.has(a)) return a;
    }
    return null;
  });

  async ngOnInit(): Promise<void> {
    this.lk.load();
    this.route.paramMap.subscribe((p) => this.load(Number(p.get('id'))));
  }

  async load(id = this.t()?.id): Promise<void> {
    try {
      this.t.set(await this.api.get(`/tickets/${id}`));
    } catch (e: any) {
      this.toast.error(errorMessage(e));
      if (e?.status === 403 || e?.status === 404) this.router.navigate(['/']);
    }
  }

  /** Ouvre la fenêtre d'une action, préremplie. */
  open(d: Dialog): void {
    const t = this.t();
    this.m = {};
    if (d === 'qualify') {
      this.m = { type: t.type ?? (t.catalog_item ? 'demande' : 'incident'), category_id: t.category?.id ?? null, catalog_item_id: t.catalog_item?.id ?? null,
        it_service_id: t.it_service?.id ?? null, group_id: t.group?.id ?? null, form_data: { ...(t.form_data ?? {}) }, justification: '' };
      this.setPrio(t);
    }
    if (d === 'prioritize') { this.m = { justification: '' }; this.setPrio(t); }
    if (d === 'assign') this.m = { group_id: t.group?.id ?? null, assignee_id: t.assignee?.id ?? null };
    if (d === 'escalate') this.m = { level: t.level === 'N1' ? 'N2' : 'N3', group_id: null, diagnosis: '' };
    if (d === 'supplier') this.m = { supplier_id: null, reference: '', suspend: true };
    if (d === 'suspend') this.m = { type: 'demandeur', reason: '', question: '' };
    if (d === 'resolve') this.m = { cause: '', solution: '', downtime_minutes: t.measures?.downtime_minutes ?? null };
    if (d === 'security') this.m = { isolation_decided: t.isolation_decided, isolation_note: t.isolation_note ?? '' };
    if (d === 'link') { this.m = { parent_id: t.parent?.id ?? null, problem_id: t.problem?.id ?? null, article_id: null }; this.searchKb(t.title); }
    if (d === 'downtime') this.m = { downtime_minutes: t.measures?.downtime_minutes ?? 0 };
    if (d === 'article') this.m = { title: t.title, category_id: t.category?.id ?? null, symptoms: t.symptoms ?? t.description, cause: t.cause ?? '', solution: t.solution ?? '', visibility: 'interne', keywords: '' };
    if (d === 'change_approver') this.approverId.set(null);
    this.dialog.set(d);
  }

  private setPrio(t: any): void {
    this.impact.set(t.impact ?? null);
    this.gravity.set(t.gravity ?? null);
    this.doubtImpact.set(false);
    this.doubtGravity.set(false);
    this.spread.set(!!t.security_spread);
  }

  close(): void { this.dialog.set(null); }

  /** Exécute une action du cycle de vie. */
  async act(action: string, body: any = {}, success = 'Ticket mis à jour.'): Promise<void> {
    this.busy.set(true);
    try {
      this.t.set(await this.api.post(`/tickets/${this.t().id}/actions/${action}`, body));
      this.dialog.set(null);
      this.toast.show(success);
    } catch (e) {
      this.toast.error(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }

  prioBody(): any {
    return { impact: this.impact(), gravity: this.gravity(), doubt_impact: this.doubtImpact(), doubt_gravity: this.doubtGravity(), security_spread: this.spread() };
  }

  submitQualify(): void {
    const body: any = { ...this.m };
    if (body.type === 'incident') Object.assign(body, this.prioBody());
    else body.form_data = this.m.form_data;
    if (this.approverId()) body.approver_id = this.approverId();
    this.act('qualify', body, 'Ticket qualifié.');
  }

  runPrimary(): void {
    const a = this.primaryAction();
    if (!a) return;
    if (['qualify', 'resolve', 'close'].includes(a)) this.open(a as Dialog);
    else if (a === 'approve') this.open('approve');
    else this.act(a, {}, ({ take_charge: 'Prise en charge confirmée au demandeur.', start: 'Traitement démarré.', resume: 'Traitement repris.', accept: 'Merci, le ticket est clos.' } as any)[a]);
  }

  primaryLabel(): string {
    return ({ approve: 'Approuver / refuser', qualify: 'Qualifier', take_charge: 'Prendre en charge', start: 'Démarrer le traitement', resume: 'Reprendre', resolve: 'Résoudre', accept: 'Confirmer la résolution', close: 'Clôturer' } as any)[this.primaryAction() ?? ''] ?? '';
  }

  async sendReply(): Promise<void> {
    const body = this.reply.trim();
    if (!body) return;
    const action = this.isAgent() ? (this.replyPublic() ? 'reply' : 'note') : 'comment';
    await this.act(action, { body, time_spent: this.timeSpent }, this.replyPublic() || !this.isAgent() ? 'Message envoyé.' : 'Note interne ajoutée.');
    this.reply = '';
    this.timeSpent = null;
  }

  async upload(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    for (const f of Array.from(input.files ?? [])) {
      const fd = new FormData();
      fd.append('file', f);
      try { await this.api.post(`/tickets/${this.t().id}/attachments`, fd); this.toast.show(`${f.name} ajouté.`); }
      catch (e) { this.toast.error(`${f.name} : ${errorMessage(e)}`); }
    }
    input.value = '';
    this.load();
  }

  download(a: any): void { this.api.download(`/attachments/${a.id}`, undefined, a.original_name).catch((e) => this.toast.error(errorMessage(e))); }

  async searchKb(q: string = this.kbQuery): Promise<void> {
    try { this.kb.set((await this.api.get<any[]>('/kb', { q })).slice(0, 8)); } catch { this.kb.set([]); }
  }

  async createArticle(): Promise<void> {
    this.busy.set(true);
    try {
      const a = await this.api.post('/kb', { ...this.m, source_ticket_id: this.t().id });
      this.toast.show('Article créé en brouillon dans la base de connaissances.');
      this.dialog.set(null);
      this.router.navigate(['/connaissances', a.id, 'modifier']);
    } catch (e) { this.toast.error(errorMessage(e)); } finally { this.busy.set(false); }
  }

  async sendSurvey(): Promise<void> {
    if (!this.survey.rating) return;
    try {
      this.t.set(await this.api.post(`/tickets/${this.t().id}/survey`, this.survey));
      this.toast.show('Merci pour votre avis !');
    } catch (e) { this.toast.error(errorMessage(e)); }
  }

  eventIcon(type: string): string {
    return ({ creation: 'plus', statut: 'refresh', champ: 'edit', note: 'lock', reponse: 'mail', escalade: 'arrowUp', notification: 'bell',
      validation: 'checkCircle', piece_jointe: 'paperclip', lien: 'link', probleme: 'bug', securite: 'shield', enquete: 'star' } as any)[type] ?? 'info';
  }

  reasons(type: string): any[] { return (this.lk.data()?.reasons ?? []).filter((r) => r.type === type); }

  deadlineState(due: string | null, done: string | null): string {
    if (!due) return '';
    if (done) return new Date(done) <= new Date(due) ? 'ok' : 'danger';
    return new Date() > new Date(due) ? 'danger' : '';
  }

  stars = [1, 2, 3, 4, 5];
}
