package np.com.packrscourier.accounting.tracking;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.PowerManager;
import android.provider.Settings;

import androidx.core.content.ContextCompat;

import com.getcapacitor.JSObject;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;

/**
 * The web app's handle on {@link RiderTrackingService}.
 *
 * start() hands the service the API address and the rider's own token, asks for
 * the permissions it needs, and starts it; from then on the service runs and
 * sends by itself, whether or not this app is open. stop() is for check-out and
 * sign-out. status() tells the rider screen what to show, including whether the
 * phone is set to let tracking survive with the app closed.
 */
@CapacitorPlugin(
    name = "RiderTracking",
    permissions = {
        @Permission(alias = "location", strings = {
            Manifest.permission.ACCESS_FINE_LOCATION,
            Manifest.permission.ACCESS_COARSE_LOCATION,
        }),
        @Permission(alias = "background", strings = { Manifest.permission.ACCESS_BACKGROUND_LOCATION }),
        @Permission(alias = "notifications", strings = { Manifest.permission.POST_NOTIFICATIONS }),
    }
)
public class RiderTrackingPlugin extends Plugin {

    @PluginMethod
    public void start(PluginCall call) {
        String apiUrl = call.getString("apiUrl");
        String token = call.getString("token");
        if (apiUrl == null || token == null || token.isEmpty()) {
            call.reject("apiUrl and token are required");
            return;
        }
        new TrackingStore(getContext()).start(apiUrl, token, RiderTrackingService.today());

        if (getPermissionState("location") != PermissionState.GRANTED) {
            requestPermissionForAlias("location", call, "afterLocation");
            return;
        }
        afterLocation(call);
    }

    @PermissionCallback
    private void afterLocation(PluginCall call) {
        if (getPermissionState("location") != PermissionState.GRANTED) {
            new TrackingStore(getContext()).stop();
            call.reject("Location permission was not given.", "denied");
            return;
        }
        // The notification is how the rider knows sharing is on; ask once on
        // Android 13+, but track either way.
        if (Build.VERSION.SDK_INT >= 33 && getPermissionState("notifications") == PermissionState.PROMPT) {
            requestPermissionForAlias("notifications", call, "afterNotifications");
            return;
        }
        afterNotifications(call);
    }

    @PermissionCallback
    private void afterNotifications(PluginCall call) {
        try {
            RiderTrackingService.start(getContext());
        } catch (RuntimeException e) {
            call.reject("Could not start location sharing: " + e.getMessage());
            return;
        }
        call.resolve(status());
    }

    @PluginMethod
    public void stop(PluginCall call) {
        TrackingStore store = new TrackingStore(getContext());
        if (Boolean.TRUE.equals(call.getBoolean("forget", false))) {
            RiderTrackingService.stop(getContext());
            store.forget();
        } else {
            store.stop();
            RiderTrackingService.stop(getContext());
        }
        call.resolve(status());
    }

    @PluginMethod
    public void status(PluginCall call) {
        call.resolve(status());
    }

    /** Ask for "Allow all the time", which lets tracking restart after a phone restart. */
    @PluginMethod
    public void requestBackgroundLocation(PluginCall call) {
        if (Build.VERSION.SDK_INT < 29 || getPermissionState("background") == PermissionState.GRANTED) {
            call.resolve(status());
            return;
        }
        requestPermissionForAlias("background", call, "afterBackground");
    }

    @PermissionCallback
    private void afterBackground(PluginCall call) {
        if (getPermissionState("background") != PermissionState.GRANTED) {
            // Android 11+ only offers "all the time" on the settings page.
            openAppSettings();
        }
        call.resolve(status());
    }

    /** Ask to be left out of battery saving, so the phone does not stop the service to save power. */
    @SuppressLint("BatteryLife")
    @PluginMethod
    public void requestUnrestrictedBattery(PluginCall call) {
        Context ctx = getContext();
        if (!batteryUnrestricted()) {
            try {
                Intent i = new Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS)
                    .setData(Uri.parse("package:" + ctx.getPackageName()))
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                ctx.startActivity(i);
            } catch (RuntimeException e) {
                openAppSettings();
            }
        }
        call.resolve(status());
    }

    @PluginMethod
    public void openSettings(PluginCall call) {
        openAppSettings();
        call.resolve();
    }

    private void openAppSettings() {
        Context ctx = getContext();
        Intent i = new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS)
            .setData(Uri.parse("package:" + ctx.getPackageName()))
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
        ctx.startActivity(i);
    }

    private boolean batteryUnrestricted() {
        PowerManager pm = (PowerManager) getContext().getSystemService(Context.POWER_SERVICE);
        return pm == null || pm.isIgnoringBatteryOptimizations(getContext().getPackageName());
    }

    private boolean granted(String permission) {
        return ContextCompat.checkSelfPermission(getContext(), permission) == PackageManager.PERMISSION_GRANTED;
    }

    private JSObject status() {
        TrackingStore store = new TrackingStore(getContext());
        JSObject o = new JSObject();
        o.put("active", store.isActive());
        o.put("queued", store.size());
        o.put("location", granted(Manifest.permission.ACCESS_FINE_LOCATION)
            || granted(Manifest.permission.ACCESS_COARSE_LOCATION));
        o.put("background", Build.VERSION.SDK_INT < 29
            || granted(Manifest.permission.ACCESS_BACKGROUND_LOCATION));
        o.put("batteryUnrestricted", batteryUnrestricted());
        o.put("notifications", Build.VERSION.SDK_INT < 33
            || granted(Manifest.permission.POST_NOTIFICATIONS));
        return o;
    }
}
