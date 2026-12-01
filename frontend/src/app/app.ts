import { Component, inject } from '@angular/core';
import { RouterOutlet } from '@angular/router';
import { App as CapApp } from '@capacitor/app';
import { AuthService } from './core/auth.service';
import { PlatformService } from './core/platform.service';

@Component({
  selector: 'app-root',
  imports: [RouterOutlet],
  template: '<router-outlet />',
})
export class App {
  private auth = inject(AuthService);
  private platform = inject(PlatformService);
  private hiddenAt = 0;

  constructor() {
    if (!this.platform.native) return;
    // Application mobile : verrouillage après 5 minutes en arrière-plan quand l'empreinte est activée
    CapApp.addListener('appStateChange', ({ isActive }) => {
      if (!isActive) { this.hiddenAt = Date.now(); return; }
      if (this.hiddenAt && Date.now() - this.hiddenAt > 5 * 60_000 && this.auth.biometricEnrolled() && this.auth.user()) this.auth.lock();
      this.hiddenAt = 0;
    });
    CapApp.addListener('backButton', ({ canGoBack }) => { canGoBack ? history.back() : CapApp.minimizeApp(); });
  }
}
