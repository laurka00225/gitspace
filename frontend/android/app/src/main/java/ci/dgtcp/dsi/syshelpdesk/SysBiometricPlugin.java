package ci.dgtcp.dsi.syshelpdesk;

import android.content.Context;
import android.content.SharedPreferences;
import android.os.Build;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;

import androidx.annotation.NonNull;
import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.FragmentActivity;

import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

import java.nio.charset.StandardCharsets;
import java.security.KeyStore;

import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

/**
 * Connexion par empreinte digitale / reconnaissance faciale.
 * Le jeton de session est chiffré (AES-GCM) avec une clé non exportable de l'Android Keystore
 * et n'est rendu à l'application qu'après une authentification biométrique réussie.
 */
@CapacitorPlugin(name = "SysBiometric")
public class SysBiometricPlugin extends Plugin {

    private static final String KEY_ALIAS = "syshelpdesk_session_key";
    private static final String PREFS = "syshelpdesk_secure";

    private int authenticators() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            return BiometricManager.Authenticators.BIOMETRIC_STRONG
                | BiometricManager.Authenticators.BIOMETRIC_WEAK
                | BiometricManager.Authenticators.DEVICE_CREDENTIAL;
        }
        return BiometricManager.Authenticators.BIOMETRIC_WEAK;
    }

    private SharedPreferences prefs() {
        return getContext().getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    @PluginMethod
    public void isAvailable(PluginCall call) {
        int code = BiometricManager.from(getContext()).canAuthenticate(authenticators());
        JSObject r = new JSObject();
        r.put("available", code == BiometricManager.BIOMETRIC_SUCCESS);
        switch (code) {
            case BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED: r.put("reason", "Aucune empreinte ni visage enregistré sur le téléphone"); break;
            case BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE: r.put("reason", "Pas de capteur biométrique"); break;
            case BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE: r.put("reason", "Capteur biométrique indisponible"); break;
            default: break;
        }
        call.resolve(r);
    }

    @PluginMethod
    public void hasCredential(PluginCall call) {
        JSObject r = new JSObject();
        r.put("enrolled", prefs().contains("token"));
        r.put("user", prefs().getString("user", null));
        call.resolve(r);
    }

    @PluginMethod
    public void hasFirebase(PluginCall call) {
        int id = getContext().getResources().getIdentifier("google_app_id", "string", getContext().getPackageName());
        JSObject r = new JSObject();
        r.put("value", id != 0);
        call.resolve(r);
    }

    @PluginMethod
    public void enroll(PluginCall call) {
        String token = call.getString("token");
        String user = call.getString("user", "");
        if (token == null || token.isEmpty()) {
            call.reject("Jeton manquant");
            return;
        }
        prompt(call, call.getString("title", "Activer la connexion par empreinte"), call.getString("subtitle", ""), () -> {
            try {
                Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
                cipher.init(Cipher.ENCRYPT_MODE, key());
                byte[] enc = cipher.doFinal(token.getBytes(StandardCharsets.UTF_8));
                prefs().edit()
                    .putString("token", Base64.encodeToString(enc, Base64.NO_WRAP))
                    .putString("iv", Base64.encodeToString(cipher.getIV(), Base64.NO_WRAP))
                    .putString("user", user)
                    .apply();
                call.resolve();
            } catch (Exception e) {
                call.reject("Chiffrement impossible : " + e.getMessage());
            }
        });
    }

    @PluginMethod
    public void unlock(PluginCall call) {
        if (!prefs().contains("token")) {
            call.reject("Connexion par empreinte non activée");
            return;
        }
        prompt(call, call.getString("title", "Connexion"), call.getString("subtitle", ""), () -> {
            try {
                byte[] iv = Base64.decode(prefs().getString("iv", ""), Base64.NO_WRAP);
                byte[] enc = Base64.decode(prefs().getString("token", ""), Base64.NO_WRAP);
                Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
                cipher.init(Cipher.DECRYPT_MODE, key(), new GCMParameterSpec(128, iv));
                JSObject r = new JSObject();
                r.put("token", new String(cipher.doFinal(enc), StandardCharsets.UTF_8));
                r.put("user", prefs().getString("user", ""));
                call.resolve(r);
            } catch (Exception e) {
                prefs().edit().clear().apply();
                call.reject("Session illisible, reconnectez-vous avec le mot de passe");
            }
        });
    }

    @PluginMethod
    public void clear(PluginCall call) {
        prefs().edit().clear().apply();
        try {
            KeyStore ks = KeyStore.getInstance("AndroidKeyStore");
            ks.load(null);
            ks.deleteEntry(KEY_ALIAS);
        } catch (Exception ignored) {
        }
        call.resolve();
    }

    private SecretKey key() throws Exception {
        KeyStore ks = KeyStore.getInstance("AndroidKeyStore");
        ks.load(null);
        if (ks.containsAlias(KEY_ALIAS)) {
            return ((KeyStore.SecretKeyEntry) ks.getEntry(KEY_ALIAS, null)).getSecretKey();
        }
        KeyGenerator kg = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore");
        kg.init(new KeyGenParameterSpec.Builder(KEY_ALIAS, KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
            .setKeySize(256)
            .build());
        return kg.generateKey();
    }

    /** Affiche la fenêtre système d'authentification biométrique. */
    private void prompt(PluginCall call, String title, String subtitle, Runnable onSuccess) {
        FragmentActivity activity = getActivity();
        activity.runOnUiThread(() -> {
            BiometricPrompt.PromptInfo.Builder info = new BiometricPrompt.PromptInfo.Builder()
                .setTitle(title)
                .setAllowedAuthenticators(authenticators());
            if (subtitle != null && !subtitle.isEmpty()) {
                info.setSubtitle(subtitle);
            }
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) {
                info.setNegativeButtonText("Annuler");
            }
            BiometricPrompt bp = new BiometricPrompt(activity, ContextCompat.getMainExecutor(getContext()),
                new BiometricPrompt.AuthenticationCallback() {
                    @Override
                    public void onAuthenticationSucceeded(@NonNull BiometricPrompt.AuthenticationResult result) {
                        onSuccess.run();
                    }

                    @Override
                    public void onAuthenticationError(int code, @NonNull CharSequence msg) {
                        call.reject(code == BiometricPrompt.ERROR_USER_CANCELED || code == BiometricPrompt.ERROR_NEGATIVE_BUTTON
                            || code == BiometricPrompt.ERROR_CANCELED ? "Annulé" : msg.toString());
                    }
                });
            bp.authenticate(info.build());
        });
    }
}
