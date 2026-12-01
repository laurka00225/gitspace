import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';
import { AuthService } from './auth.service';
import { Role } from './models';

/** Ajoute le jeton ; une réponse 401 renvoie vers la connexion. */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  const token = auth.token();
  const r = token ? req.clone({ setHeaders: { Authorization: `Bearer ${token}`, Accept: 'application/json' } }) : req.clone({ setHeaders: { Accept: 'application/json' } });
  return next(r).pipe(
    catchError((e: HttpErrorResponse) => {
      if (e.status === 401 && !req.url.endsWith('/auth/login')) {
        auth.clear();
        router.navigate(['/connexion'], { queryParams: { retour: router.url } });
      }
      return throwError(() => e);
    }),
  );
};

/** Authentification obligatoire. */
export const authGuard: CanActivateFn = async (_r, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (!auth.token()) return router.createUrlTree(['/connexion'], { queryParams: { retour: state.url } });
  if (!auth.user()) {
    const u = await auth.refresh();
    if (!u) return router.createUrlTree(['/connexion'], { queryParams: { retour: state.url } });
  }
  return true;
};

/** Accès réservé à certains profils (le contrôle réel est fait par l'API). */
export const roleGuard = (...roles: Role[]): CanActivateFn => () => {
  const auth = inject(AuthService);
  return auth.hasRole(...roles) ? true : inject(Router).createUrlTree(['/acces-refuse']);
};

export const agentGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  return auth.isAgent() ? true : inject(Router).createUrlTree(['/acces-refuse']);
};
