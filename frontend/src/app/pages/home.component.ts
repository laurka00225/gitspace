import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { DatePipe, NgTemplateOutlet } from '@angular/common';
import { ApiService } from '../core/api.service';
import { AuthService } from '../core/auth.service';
import { LookupService } from '../core/ui.service';
import { UI } from '../shared/ui';

@Component({
  selector: 'app-home',
  imports: [RouterLink, DatePipe, NgTemplateOutlet, ...UI],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './home.component.html',
  styleUrl: './home.component.scss',
})
export class HomeComponent implements OnInit {
  auth = inject(AuthService);
  private api = inject(ApiService);
  private lookups = inject(LookupService);
  router = inject(Router);

  readonly dash = signal<any>(null);
  readonly portal = signal<any>(null);
  readonly catalog = computed(() => this.lookups.data()?.catalog ?? []);
  readonly isStaff = computed(() => this.auth.isAgent() || this.auth.hasRole('dsi', 'admin'));
  readonly hello = computed(() => {
    const h = new Date().getHours();
    return (h < 18 ? 'Bonjour' : 'Bonsoir') + ', ' + (this.auth.user()?.name?.split(' ')[0] ?? '');
  });

  readonly trendMax = computed(() => Math.max(1, ...(this.dash()?.trend ?? []).flatMap((d: any) => [d.received, d.resolved])));

  async ngOnInit(): Promise<void> {
    if (this.isStaff()) {
      this.dash.set(await this.api.get('/dashboard'));
    } else {
      this.lookups.load();
      this.portal.set(await this.api.get('/portal'));
    }
  }

  max(obj: Record<string, number> | null | undefined): number {
    return Math.max(1, ...Object.values(obj ?? {}));
  }

  bars(obj: Record<string, number> | null | undefined): { k: string; v: number }[] {
    return Object.entries(obj ?? {}).map(([k, v]) => ({ k, v }));
  }

  go(scope: string): void {
    this.router.navigate(['/tickets'], { queryParams: { scope } });
  }

  statusLabel(s: string): string {
    return this.lookups.data()?.statuses?.[s] ?? s.replace(/_/g, ' ');
  }

  constructor() { this.lookups.load(); }
}
