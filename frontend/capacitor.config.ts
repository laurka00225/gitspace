import type { CapacitorConfig } from '@capacitor/cli';

const config: CapacitorConfig = {
  appId: 'ci.dgtcp.dsi.syshelpdesk',
  appName: 'SysHelpdesk',
  webDir: 'dist/frontend/browser',
  android: {
    // Serveur interne en HTTP possible (réseau du Service Système)
    allowMixedContent: true,
  },
  plugins: {
    // Requêtes HTTP natives : pas de contrainte CORS vers l'API interne
    CapacitorHttp: { enabled: true },
    LocalNotifications: { smallIcon: 'ic_stat_notify', iconColor: '#2E7D32' },
    PushNotifications: { presentationOptions: ['badge', 'sound', 'alert'] },
  },
};

export default config;
