import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { apiBase } from './platform.service';

/** Accès à l'API Laravel. Toutes les méthodes renvoient des promesses. */
@Injectable({ providedIn: 'root' })
export class ApiService {
  private http = inject(HttpClient);

  private params(p?: Record<string, any>): HttpParams {
    let hp = new HttpParams();
    for (const [k, v] of Object.entries(p ?? {})) {
      if (v === null || v === undefined || v === '') continue;
      if (Array.isArray(v)) v.forEach((x) => (hp = hp.append(k + '[]', String(x))));
      else hp = hp.set(k, String(v));
    }
    return hp;
  }

  get<T = any>(url: string, params?: Record<string, any>): Promise<T> {
    return firstValueFrom(this.http.get<T>(apiBase() + url, { params: this.params(params) }));
  }
  post<T = any>(url: string, body: any = {}): Promise<T> {
    return firstValueFrom(this.http.post<T>(apiBase() + url, body));
  }
  put<T = any>(url: string, body: any = {}): Promise<T> {
    return firstValueFrom(this.http.put<T>(apiBase() + url, body));
  }
  delete<T = any>(url: string): Promise<T> {
    return firstValueFrom(this.http.delete<T>(apiBase() + url));
  }

  /** Téléchargement d'un fichier (CSV, PDF, pièce jointe) avec le jeton d'authentification. */
  async download(url: string, params?: Record<string, any>, fallbackName = 'export'): Promise<void> {
    const res = await firstValueFrom(this.http.get(apiBase() + url, { params: this.params(params), responseType: 'blob', observe: 'response' }));
    const cd = res.headers.get('Content-Disposition') ?? '';
    const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
    const name = m ? decodeURIComponent(m[1]) : fallbackName;
    const a = document.createElement('a');
    a.href = URL.createObjectURL(res.body!);
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 2000);
  }
}

/** Message lisible à partir d'une erreur HTTP Laravel. */
export function errorMessage(e: any): string {
  const err = e?.error;
  if (err?.errors) return Object.values(err.errors).flat().join(' ');
  if (err?.message) return err.message;
  if (e?.status === 0) return 'Serveur injoignable. Vérifiez votre connexion.';
  return 'Une erreur est survenue.';
}
