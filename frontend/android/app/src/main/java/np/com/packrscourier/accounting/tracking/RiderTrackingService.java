package np.com.packrscourier.accounting.tracking;

import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.pm.ServiceInfo;
import android.location.Location;
import android.os.Build;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;

import androidx.annotation.Nullable;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import androidx.core.content.ContextCompat;

import com.google.android.gms.location.FusedLocationProviderClient;
import com.google.android.gms.location.LocationCallback;
import com.google.android.gms.location.LocationRequest;
import com.google.android.gms.location.LocationResult;
import com.google.android.gms.location.LocationServices;
import com.google.android.gms.location.Priority;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.util.Date;
import java.util.List;
import java.util.Locale;
import java.util.TimeZone;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

import np.com.packrscourier.accounting.MainActivity;

/**
 * Keeps a rider's location going to Packrs for the length of their shift, with
 * or without the app on screen.
 *
 * The web view cannot do this: once the app is swiped away the JavaScript that
 * used to send fixes is gone with it, and the map went quiet a few minutes into
 * every shift. This service is native, runs in the foreground with its own
 * notification (so the rider can always see that sharing is on), reads the
 * fused location provider, and posts fixes itself with the rider's own token.
 *
 * Fixes are written to disk before they are sent and removed only once the
 * server has them, so a dead zone or a dropped connection delays them rather
 * than losing them. The shift ends — and the service stops — when the server
 * says the rider has checked out, when the token is refused, when the rider
 * signs out, or at the end of the local day the shift started on.
 *
 * The answer to a location post also brings what the rider should know now (a
 * new pickup, a rejected submission), which is shown as an ordinary phone
 * notification. That way an alert arrives within about a minute with the app
 * closed, and needs no push service. Off shift nothing is asked for.
 */
public class RiderTrackingService extends Service {

    static final String ACTION_START = "np.com.packrscourier.accounting.tracking.START";
    static final String ACTION_STOP = "np.com.packrscourier.accounting.tracking.STOP";

    private static final String CHANNEL_ID = "rider_tracking";
    private static final int NOTIFICATION_ID = 4107;
    private static final String ALERT_CHANNEL_ID = "rider_alerts";

    /** How often to ask for a fix. Also the heartbeat: a rider standing still still shows as live. */
    private static final long INTERVAL_MS = 30_000L;
    /** Send when this many fixes are waiting, or when the oldest has waited this long. */
    private static final int SEND_AT_COUNT = 4;
    private static final long SEND_EVERY_MS = 60_000L;
    /** The server takes up to 500 a request; smaller batches finish on a weak signal. */
    private static final int BATCH = 200;
    private static final int TIMEOUT_MS = 20_000;

    private final Handler main = new Handler(Looper.getMainLooper());
    private final ExecutorService sender = Executors.newSingleThreadExecutor();
    private FusedLocationProviderClient fused;
    private TrackingStore store;
    private boolean updatesOn = false;
    private volatile boolean sending = false;

    private final Runnable periodicSend = new Runnable() {
        @Override
        public void run() {
            send();
            main.postDelayed(this, SEND_EVERY_MS);
        }
    };

    private final LocationCallback callback = new LocationCallback() {
        @Override
        public void onLocationResult(LocationResult result) {
            if (!sameDayAsShift()) {
                // The shift belongs to the day it started on. A rider who never
                // checks out is not tracked through the night; opening the app
                // the next morning starts the new day's shift.
                endShift(false);
                return;
            }
            for (Location l : result.getLocations()) {
                store.append(toJson(l));
            }
            if (store.size() >= SEND_AT_COUNT) send();
        }
    };

    /** Start (or keep) tracking. Safe to call repeatedly. */
    static void start(Context context) {
        Intent i = new Intent(context, RiderTrackingService.class).setAction(ACTION_START);
        ContextCompat.startForegroundService(context, i);
    }

    static void stop(Context context) {
        context.stopService(new Intent(context, RiderTrackingService.class));
    }

    static String today() {
        return new SimpleDateFormat("yyyy-MM-dd", Locale.US).format(new Date());
    }

    @Override
    public void onCreate() {
        super.onCreate();
        store = new TrackingStore(this);
        fused = LocationServices.getFusedLocationProviderClient(this);
    }

    @Override
    public int onStartCommand(@Nullable Intent intent, int flags, int startId) {
        if (intent != null && ACTION_STOP.equals(intent.getAction())) {
            endShift(false);
            return START_NOT_STICKY;
        }

        // Android insists a foreground service show itself within seconds of
        // starting, whatever happens next.
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                startForeground(NOTIFICATION_ID, buildNotification(), ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
            } else {
                startForeground(NOTIFICATION_ID, buildNotification());
            }
        } catch (RuntimeException e) {
            // No location permission, or started from the background without
            // "Allow all the time". The app starts it again the next time it opens.
            stopSelf();
            return START_NOT_STICKY;
        }

        if (!store.isActive() || !sameDayAsShift()) {
            if (store.isActive()) store.stop();
            send();
            stopSelf();
            return START_NOT_STICKY;
        }

        startUpdates();
        main.removeCallbacks(periodicSend);
        main.postDelayed(periodicSend, SEND_EVERY_MS);
        send();

        // If Android has to kill the process for memory, bring the service back
        // as soon as it can; the shift state is on disk.
        return START_STICKY;
    }

    @Override
    public void onTaskRemoved(Intent rootIntent) {
        // The rider swiped the app away. That is exactly when this service has
        // to keep going, so do nothing: the shift ends on check-out, not here.
        super.onTaskRemoved(rootIntent);
    }

    @Override
    public void onDestroy() {
        main.removeCallbacks(periodicSend);
        stopUpdates();
        sender.shutdown();
        super.onDestroy();
    }

    @Nullable
    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    private void startUpdates() {
        if (updatesOn) return;
        LocationRequest request = new LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, INTERVAL_MS)
            .setMinUpdateIntervalMillis(INTERVAL_MS / 2)
            .setWaitForAccurateLocation(false)
            .build();
        try {
            fused.requestLocationUpdates(request, callback, Looper.getMainLooper());
            updatesOn = true;
        } catch (SecurityException e) {
            endShift(false);
        }
    }

    private void stopUpdates() {
        if (!updatesOn) return;
        fused.removeLocationUpdates(callback);
        updatesOn = false;
    }

    private boolean sameDayAsShift() {
        String day = store.getDay();
        return day == null || day.equals(today());
    }

    /**
     * End the shift on this phone. {@code forget} also throws away the token and
     * anything unsent — for a refused token or a rider who has left, where
     * sending more would only be refused again.
     */
    private void endShift(boolean forget) {
        stopUpdates();
        if (forget) {
            store.forget();
        } else {
            store.stop();
            send(); // whatever is left, one last try
        }
        main.post(() -> {
            stopForeground(STOP_FOREGROUND_REMOVE);
            stopSelf();
        });
    }

    private void send() {
        if (sending) return;
        sending = true;
        sender.execute(() -> {
            try {
                drain();
            } finally {
                sending = false;
            }
        });
    }

    /** Send waiting fixes, oldest first, until the queue is empty or the server cannot be reached. */
    private void drain() {
        String apiUrl = store.getApiUrl();
        String token = store.getToken();
        if (apiUrl == null || token == null) return;

        for (int round = 0; round < 50; round++) {
            List<JSONObject> batch = store.peek(BATCH);
            if (batch.isEmpty()) return;

            JSONArray pings = new JSONArray();
            for (JSONObject p : batch) pings.put(p);

            // Alerts shown since the last post. The server stops sending them once told.
            List<String> shown = store.shownAlerts();
            int status;
            String body;
            HttpURLConnection conn = null;
            try {
                JSONObject payload = new JSONObject().put("pings", pings);
                if (canAlert()) {
                    payload.put("alerts", true);
                    if (!shown.isEmpty()) payload.put("alerts_shown", new JSONArray(shown));
                }
                conn = (HttpURLConnection) new URL(apiUrl.replaceAll("/+$", "") + "/rider/attendance/location").openConnection();
                conn.setRequestMethod("POST");
                conn.setConnectTimeout(TIMEOUT_MS);
                conn.setReadTimeout(TIMEOUT_MS);
                conn.setDoOutput(true);
                conn.setRequestProperty("Content-Type", "application/json");
                conn.setRequestProperty("Accept", "application/json");
                conn.setRequestProperty("Authorization", "Bearer " + token);
                byte[] bytes = payload.toString().getBytes(StandardCharsets.UTF_8);
                try (OutputStream out = conn.getOutputStream()) {
                    out.write(bytes);
                }
                status = conn.getResponseCode();
                body = read(status >= 400 ? conn.getErrorStream() : conn.getInputStream());
            } catch (Exception e) {
                return; // No signal or no server: keep everything and try again later.
            } finally {
                if (conn != null) conn.disconnect();
            }

            if (status >= 200 && status < 300) {
                store.drop(batch.size());
                store.forgetShown(shown);
                showAlerts(body);
                if (checkedOut(body)) {
                    // Checked out on another device, or from the app before the
                    // service heard: the shift is over.
                    store.stop();
                    main.post(() -> endShift(false));
                    return;
                }
            } else if (status == 401 || status == 403) {
                main.post(() -> endShift(true)); // Signed out or the login was turned off.
                return;
            } else if (status == 422 && body != null && body.contains("has_left")) {
                main.post(() -> endShift(true));
                return;
            } else if (status >= 400 && status < 500 && status != 408 && status != 429) {
                // The server will never take this batch (bad data). Drop it so
                // one bad fix cannot hold up a day of good ones.
                store.drop(batch.size());
            } else {
                return; // Server busy or down: try again later.
            }
        }
    }

    /** Asked each time: the rider can turn notifications on or off mid-shift. */
    private boolean canAlert() {
        return NotificationManagerCompat.from(this).areNotificationsEnabled();
    }

    /** Show what the server says the rider should know, each alert once. */
    private void showAlerts(@Nullable String body) {
        if (body == null) return;
        try {
            JSONArray alerts = new JSONObject(body).optJSONArray("alerts");
            NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (alerts == null || nm == null) return;
            for (int i = 0; i < alerts.length(); i++) {
                JSONObject a = alerts.getJSONObject(i);
                String id = a.getString("id");
                // Kept before it is shown: a crash in between loses one buzz, not a buzz a minute.
                if (!store.markShown(id)) continue;
                nm.notify(id, 0, buildAlert(nm, id, a.optString("title"), a.optString("body")));
            }
        } catch (Exception ignored) {
            // An alert must never get in the way of the location it came with.
        }
    }

    private Notification buildAlert(NotificationManager nm, String id, String title, String text) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel ch = new NotificationChannel(
                ALERT_CHANNEL_ID, "Pickups and submissions", NotificationManager.IMPORTANCE_HIGH);
            ch.setDescription("New pickups, rejected submissions and days to hand in.");
            nm.createNotificationChannel(ch);
        }
        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent tap = PendingIntent.getActivity(this, id.hashCode(), open,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        return new NotificationCompat.Builder(this, ALERT_CHANNEL_ID)
            .setSmallIcon(np.com.packrscourier.accounting.R.drawable.ic_stat_location)
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(new NotificationCompat.BigTextStyle().bigText(text))
            .setAutoCancel(true)
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setDefaults(NotificationCompat.DEFAULT_ALL)
            .setContentIntent(tap)
            .build();
    }

    private static boolean checkedOut(String body) {
        if (body == null) return false;
        try {
            return new JSONObject(body).optBoolean("checked_out", false);
        } catch (Exception e) {
            return false;
        }
    }

    private static String read(@Nullable InputStream in) {
        if (in == null) return null;
        StringBuilder sb = new StringBuilder();
        try (BufferedReader r = new BufferedReader(new InputStreamReader(in, StandardCharsets.UTF_8))) {
            String line;
            while ((line = r.readLine()) != null) sb.append(line);
        } catch (Exception ignored) {
            // A body we cannot read is treated as no body.
        }
        return sb.toString();
    }

    private static JSONObject toJson(Location l) {
        JSONObject o = new JSONObject();
        try {
            o.put("lat", l.getLatitude());
            o.put("lng", l.getLongitude());
            if (l.hasAccuracy()) o.put("accuracy", l.getAccuracy());
            SimpleDateFormat iso = new SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US);
            iso.setTimeZone(TimeZone.getTimeZone("UTC"));
            o.put("recorded_at", iso.format(new Date(l.getTime())));
        } catch (Exception ignored) {
            // JSONObject.put only throws on NaN, which a real fix never is.
        }
        return o;
    }

    private Notification buildNotification() {
        NotificationManager nm = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && nm != null) {
            NotificationChannel ch = new NotificationChannel(
                CHANNEL_ID, "Shift location sharing", NotificationManager.IMPORTANCE_LOW);
            ch.setDescription("Shown while Packrs is sharing your location during your shift.");
            ch.setShowBadge(false);
            nm.createNotificationChannel(ch);
        }
        Intent open = new Intent(this, MainActivity.class).addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP);
        PendingIntent tap = PendingIntent.getActivity(this, 0, open,
            PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        return new NotificationCompat.Builder(this, CHANNEL_ID)
            .setSmallIcon(np.com.packrscourier.accounting.R.drawable.ic_stat_location)
            .setContentTitle("Packrs — location on")
            .setContentText("Sharing your location with the office until you check out.")
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setCategory(NotificationCompat.CATEGORY_SERVICE)
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setContentIntent(tap)
            .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
            .build();
    }
}
