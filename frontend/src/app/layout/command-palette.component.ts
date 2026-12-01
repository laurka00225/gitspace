import { ChangeDetectionStrategy, Component, ElementRef, HostListener, computed, inject, output, signal, viewChild, AfterViewInit } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { PlatformService } from '../core/platform.service';
import { IconComponent } from '../shared/icon.component';
import { PriorityBadgeComponent } from '../shared/ui';

interface Cmd { label: string; icon: string; hint?: string; run: () => void; }

/** Palette de commandes (Ctrl+K) : recherche de tickets et d'articles, navigation rapide. */
@Component({
  selector: 'app-command-palette',
  imports: [FormsModule, IconComponent, PriorityBadgeComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="cp-backdrop" (mousedown)="$event.target === $event.currentTarget && closed.emit()">
    <div class="cp" role="dialog" aria-label="Recherche rapide">
      <div class="cp-in"><app-icon name="search" [size]="18" />
        <input #inp [(ngModel)]="q" (ngModelChange)="search()" placeholder="Rechercher un ticket, un article, une page…" (keydown)="key($event)" />
        <kbd>Échap</kbd></div>
      <div class="cp-list">
        @if (tickets().length) { <div class="cp-sec">Tickets</div> }
        @for (t of tickets(); track t.id; let i = $index) {
          <button [class.on]="sel() === i" (mouseenter)="sel.set(i)" (click)="open(i)">
            <app-prio [value]="t.priority" /><span class="mono">{{ t.number }}</span><span class="grow">{{ t.title }}</span><small>{{ t.status_label }}</small></button>
        }
        @if (articles().length) { <div class="cp-sec">Base de connaissances</div> }
        @for (a of articles(); track a.id; let j = $index) {
          <button [class.on]="sel() === tickets().length + j" (mouseenter)="sel.set(tickets().length + j)" (click)="open(tickets().length + j)">
            <app-icon name="book" [size]="16" /><span class="grow">{{ a.title }}</span></button>
        }
        <div class="cp-sec">Actions</div>
        @for (c of filtered(); track c.label; let k = $index) {
          <button [class.on]="sel() === offset() + k" (mouseenter)="sel.set(offset() + k)" (click)="open(offset() + k)">
            <app-icon [name]="c.icon" [size]="16" /><span class="grow">{{ c.label }}</span>@if (c.hint) { <small>{{ c.hint }}</small> }</button>
        }
      </div>
      <div class="cp-foot"><span><kbd>↑</kbd><kbd>↓</kbd> naviguer</span><span><kbd>Entrée</kbd> ouvrir</span><span><kbd>Ctrl</kbd><kbd>K</kbd> ouvrir la recherche</span></div>
    </div>
  </div>`,
  styles: [`
    .cp-backdrop{position:fixed;inset:0;z-index:150;background:rgba(13,22,48,.45);backdrop-filter:blur(3px);display:flex;justify-content:center;padding:12vh 16px 0;animation:fade .12s}
    .cp{width:100%;max-width:640px;max-height:70vh;display:flex;flex-direction:column;background:var(--surface);border:1px solid var(--border);border-radius:16px;box-shadow:var(--shadow-lg);overflow:hidden;animation:pop .14s ease-out}
    .cp-in{display:flex;align-items:center;gap:10px;padding:14px 16px;border-bottom:1px solid var(--border);color:var(--text-3)}
    .cp-in input{flex:1;border:0;outline:none;background:transparent;font:inherit;font-size:16px;color:var(--text)}
    .cp-list{overflow:auto;padding:6px}
    .cp-sec{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--text-3);padding:10px 10px 4px}
    .cp-list button{display:flex;align-items:center;gap:10px;width:100%;padding:9px 10px;border:0;border-radius:10px;background:none;font:inherit;color:var(--text);cursor:pointer;text-align:left}
    .cp-list button.on{background:var(--primary-50);color:var(--primary)}
    .cp-list small{color:var(--text-3)}
    .grow{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .cp-foot{display:flex;gap:16px;padding:9px 14px;border-top:1px solid var(--border);font-size:12px;color:var(--text-3);background:var(--surface-2)}
    kbd{font:inherit;font-size:11px;border:1px solid var(--border-strong);border-bottom-width:2px;border-radius:5px;padding:0 5px;margin-right:3px;background:var(--surface);color:var(--text-2)}
  `],
})
export class CommandPaletteComponent implements AfterViewInit {
  private api = inject(ApiService);
  private router = inject(Router);
  private auth = inject(AuthService);
  private platform = inject(PlatformService);
  readonly closed = output<void>();
  readonly inp = viewChild<ElementRef<HTMLInputElement>>('inp');
  readonly tickets = signal<any[]>([]);
  readonly articles = signal<any[]>([]);
  readonly sel = signal(0);
  readonly query = signal('');
  q = '';
  private t: any;

  private readonly cmds: Cmd[] = [
    { label: 'Nouvelle saisine', icon: 'plus', hint: 'N', run: () => this.go('/tickets/nouveau') },
    { label: 'Signaler un incident', icon: 'alert', run: () => this.router.navigate(['/tickets/nouveau'], { queryParams: { type: 'incident' } }) },
    { label: 'Mes demandes', icon: 'inbox', run: () => this.go('/mes-tickets') },
    { label: 'Tickets affectés à moi', icon: 'user', run: () => this.router.navigate(['/tickets'], { queryParams: { scope: 'assigned' } }) },
    { label: 'Tickets en retard', icon: 'alert', run: () => this.router.navigate(['/tickets'], { queryParams: { scope: 'late' } }) },
    { label: 'Vue Kanban', icon: 'layers', run: () => this.router.navigate(['/tickets'], { queryParams: { vue: 'kanban' } }) },
    { label: 'Validations', icon: 'checkCircle', run: () => this.go('/validations') },
    { label: 'Base de connaissances', icon: 'book', run: () => this.go('/connaissances') },
    { label: 'Indicateurs', icon: 'chart', run: () => this.go('/indicateurs') },
    { label: 'Astreinte', icon: 'calendar', run: () => this.go('/astreinte') },
    { label: 'Réponses types', icon: 'mail', run: () => this.go('/reponses-types') },
    { label: 'Basculer le thème clair / sombre', icon: 'eye', run: () => this.platform.toggleTheme() },
    { label: 'Mon profil', icon: 'user', run: () => this.go('/profil') },
  ];
  readonly filtered = computed(() => {
    const q = this.query().toLowerCase();
    const agent = this.auth.isAgent();
    return this.cmds.filter((c) => (agent || !['Tickets affectés à moi', 'Tickets en retard', 'Vue Kanban', 'Réponses types', 'Indicateurs', 'Astreinte'].includes(c.label)))
      .filter((c) => !q || c.label.toLowerCase().includes(q));
  });
  readonly offset = computed(() => this.tickets().length + this.articles().length);

  ngAfterViewInit(): void { setTimeout(() => this.inp()?.nativeElement.focus()); }

  private go(path: string): void { this.router.navigateByUrl(path); }

  search(): void {
    this.query.set(this.q);
    this.sel.set(0);
    clearTimeout(this.t);
    if (this.q.trim().length < 2) { this.tickets.set([]); this.articles.set([]); return; }
    this.t = setTimeout(async () => {
      try {
        const r = await this.api.get('/search', { q: this.q.trim() });
        this.tickets.set(r.tickets);
        this.articles.set(r.articles);
      } catch { /* ignoré */ }
    }, 200);
  }

  key(e: KeyboardEvent): void {
    const total = this.offset() + this.filtered().length;
    if (e.key === 'ArrowDown') { this.sel.set((this.sel() + 1) % Math.max(1, total)); e.preventDefault(); }
    if (e.key === 'ArrowUp') { this.sel.set((this.sel() - 1 + total) % Math.max(1, total)); e.preventDefault(); }
    if (e.key === 'Enter') { this.open(this.sel()); e.preventDefault(); }
  }

  @HostListener('document:keydown.escape') esc(): void { this.closed.emit(); }

  open(i: number): void {
    const t = this.tickets(), a = this.articles();
    if (i < t.length) this.router.navigate(['/tickets', t[i].id]);
    else if (i < t.length + a.length) this.router.navigate(['/connaissances', a[i - t.length].id]);
    else this.filtered()[i - t.length - a.length]?.run();
    this.closed.emit();
  }
}
