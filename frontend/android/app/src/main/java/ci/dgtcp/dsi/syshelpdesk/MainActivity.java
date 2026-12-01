package ci.dgtcp.dsi.syshelpdesk;

import android.os.Bundle;

import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        // Module natif : connexion par empreinte / reconnaissance faciale
        registerPlugin(SysBiometricPlugin.class);
        super.onCreate(savedInstanceState);
    }
}
