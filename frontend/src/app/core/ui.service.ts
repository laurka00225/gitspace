import { Injectable, inject, signal } from '@angular/core';
import { ApiService } from './api.service';
import { Lookups } from './models';

export interface Toast { id: number; kind: 'ok' | 'danger' | 'info'; text: string; }

/** Messages éphémères. */
@Injectable({ providedIn: 'root' })
export class ToastService {
  readonly items = signal<Toast[]>([]);
  private seq = 0;

  show(text: string, kind: Toast['kind'] = 'ok'): void {
    const t = { id: ++this.seq, kind, text };
    this.items.update((l) => [...l, t]);
    setTimeout(() => this.dismiss(t.id), kind === 'danger' ? 7000 : 4000);
  }
  error(text: string): void { this.show(text, 'danger'); }
  dismiss(id: number): void { this.items.update((l) => l.filter((x) => x.id !== id)); }
}

/** Référentiels mis en cache pour les formulaires. */
@Injectable({ providedIn: 'root' })
export class LookupService {
  private api = inject(ApiService);
  readonly data = signal<Lookups | null>(null);
  private pending: Promise<Lookups> | null = null;

  load(force = false): Promise<Lookups> {
    if (this.data() && !force) return Promise.resolve(this.data()!);
    if (!this.pending || force) {
      this.pending = this.api.get<Lookups>('/lookups').then((d) => { this.data.set(d); return d; }).finally(() => (this.pending = null));
    }
    return this.pending;
  }
  reset(): void { this.data.set(null); }
}
