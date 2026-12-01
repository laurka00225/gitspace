import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormsModule } from '@angular/forms';
import { ApiService, errorMessage } from '../../core/api.service';
import { AuthService } from '../../core/auth.service';
import { LookupService, ToastService } from '../../core/ui.service';
import { APPROVAL_LABELS, CatalogItem } from '../../core/models';
import { UI } from '../../shared/ui';
import { DynamicFieldsComponent } from '../../shared/dynamic-fields.component';
import { UserPickerComponent } from '../../shared/user-picker.component';
import { PriorityPickerComponent } from '../../shared/priority-picker.component';

@Component({
  selector: 'app-ticket-new',
  imports: [FormsModule, RouterLink, DynamicFieldsComponent, UserPickerComponent, PriorityPickerComponent, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './ticket-new.component.html',
  styleUrl: './ticket-new.component.scss',
})
export class TicketNewComponent implements OnInit {
  private api = inject(ApiService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private toast = inject(ToastService);
  auth = inject(AuthService);
  lk = inject(LookupService);

  readonly type = signal<'incident' | 'demande' | null>(null);
  readonly catalogItem = signal<CatalogItem | null>(null);
  readonly categoryId = signal<number | null>(null);
  readonly similar = signal<any[]>([]);
  readonly articles = signal<any[]>([]);
  readonly busy = signal(false);
  readonly files = signal<File[]>([]);
  readonly error = signal('');
  readonly approvalLabels = APPROVAL_LABELS;

  t: any = { title: '', description: '', symptoms: '', workstation: '', error_message: '', it_service_id: null };
  form: Record<string, any> = {};
  // Saisie par un agent (EF-03) et qualification immédiate
  agentMode = signal(false);
  requesterId = signal<number | null>(null);
  channel = 'telephone';
  registeredAt = '';
  qualifyNow = signal(true);
  impact = signal<string | null>(null);
  gravity = signal<number | null>(null);
  doubtImpact = signal(false);
  doubtGravity = signal(false);
  spread = signal(false);
  groupId: number | null = null;

  readonly isSecurity = computed(() => !!this.lk.data()?.categories.find((c) => c.id === this.categoryId())?.is_security);
  readonly services = computed(() => (this.lk.data()?.services ?? []).filter((s) => !this.categoryId() || s.category_id === this.categoryId()));
  private timer: any;

  async ngOnInit(): Promise<void> {
    const d = await this.lk.load();
    const q = this.route.snapshot.queryParamMap;
    if (q.get('type') === 'incident' || q.get('type') === 'demande') this.type.set(q.get('type') as any);
    const cat = Number(q.get('catalogue'));
    if (cat) this.pickCatalog(d.catalog.find((c) => c.id === cat) ?? null);
    this.agentMode.set(this.auth.isAgent());
    this.registeredAt = this.localNow();
  }

  private localNow(): string {
    const n = new Date();
    n.setMinutes(n.getMinutes() - n.getTimezoneOffset());
    return n.toISOString().slice(0, 16);
  }

  setType(t: 'incident' | 'demande'): void {
    this.type.set(t);
    if (t === 'incident') this.catalogItem.set(null);
  }

  pickCatalog(c: CatalogItem | null): void {
    this.catalogItem.set(c);
    this.form = {};
    if (c) { this.type.set('demande'); this.categoryId.set(c.category_id); if (!this.t.title) this.t.title = c.name; }
  }

  onCategory(id: any): void {
    this.categoryId.set(id ? Number(id) : null);
    this.lookAround();
  }

  /** Doublons (EF-08) et articles d'auto-assistance (EF-102). */
  lookAround(): void {
    clearTimeout(this.timer);
    this.timer = setTimeout(async () => {
      const q = this.t.title?.trim();
      try {
        if (this.auth.isAgent() || q) {
          this.similar.set(await this.api.get('/tickets/similar', { q, category_id: this.categoryId(), it_service_id: this.t.it_service_id }));
        }
        if (q && q.length > 3) {
          this.articles.set((await this.api.get<any[]>('/kb', { q: q.split(/\s+/).filter((w: string) => w.length > 3).slice(0, 2).join(' '), status: this.auth.isAgent() ? 'publie' : undefined })).slice(0, 4));
        } else this.articles.set([]);
      } catch { /* aide non bloquante */ }
    }, 400);
  }

  addFiles(ev: Event): void {
    const input = ev.target as HTMLInputElement;
    this.files.update((f) => [...f, ...Array.from(input.files ?? [])]);
    input.value = '';
  }
  removeFile(i: number): void { this.files.update((f) => f.filter((_, x) => x !== i)); }

  async submit(): Promise<void> {
    this.error.set('');
    const c = this.catalogItem();
    if (this.type() === 'demande' && !c) { this.error.set('Choisissez une catégorie de demande.'); return; }
    if (!this.t.title?.trim() || !this.t.description?.trim()) { this.error.set('Le titre et la description sont obligatoires.'); return; }
    const missing = DynamicFieldsComponent.missing(c?.form_fields ?? null, this.form, this.auth.isAgent());
    if (missing.length) { this.error.set('Champs obligatoires : ' + missing.join(', ')); return; }
    const forOther = this.agentMode() && this.requesterId();
    if (this.agentMode() && !this.requesterId()) { this.error.set('Indiquez le demandeur (ou décochez « pour le compte d\'un demandeur »).'); return; }

    const body: any = {
      ...this.t, category_id: this.categoryId(), catalog_item_id: c?.id ?? null, form_data: c ? this.form : null,
    };
    if (forOther) {
      Object.assign(body, { requester_id: this.requesterId(), channel: this.channel, registered_at: this.registeredAt ? new Date(this.registeredAt).toISOString() : null });
    }
    if (this.auth.isAgent() && this.qualifyNow() && this.type()) {
      if (!this.categoryId()) { this.error.set('Choisissez la catégorie pour qualifier.'); return; }
      body.type = this.type();
      body.group_id = this.groupId;
      if (this.type() === 'incident') {
        if (!this.impact() || !this.gravity()) { this.error.set("Renseignez l'impact et la gravité."); return; }
        Object.assign(body, { impact: this.impact(), gravity: this.gravity(), doubt_impact: this.doubtImpact(), doubt_gravity: this.doubtGravity(), security_spread: this.spread() });
      }
    }
    this.busy.set(true);
    try {
      const res = await this.api.post('/tickets', body);
      for (const f of this.files()) {
        const fd = new FormData();
        fd.append('file', f);
        try { await this.api.post(`/tickets/${res.id}/attachments`, fd); } catch (e) { this.toast.error(`${f.name} : ${errorMessage(e)}`); }
      }
      this.toast.show(`Saisine enregistrée sous le numéro ${res.number}. Un accusé de réception a été envoyé.`);
      this.router.navigate(['/tickets', res.id]);
    } catch (e) {
      this.error.set(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }

  minutes(m: number | null): string {
    if (!m) return 'selon planning';
    if (m < 60) return `${m} min`;
    if (m < 600) return `${m / 60} h`;
    return `${m / 600} j ouvré${m > 600 ? 's' : ''}`;
  }
}
