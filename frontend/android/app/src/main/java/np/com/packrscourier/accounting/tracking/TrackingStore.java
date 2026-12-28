package np.com.packrscourier.accounting.tracking;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.File;
import java.io.FileOutputStream;
import java.io.FileReader;
import java.io.IOException;
import java.io.OutputStreamWriter;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.Collections;
import java.util.HashSet;
import java.util.List;
import java.util.Set;

/**
 * What the tracking service needs to outlive the app: whether a shift is on,
 * where to send fixes and as whom, and the fixes not yet sent.
 *
 * The fixes live in a file rather than in memory because the whole point of
 * this service is to keep going when the app is closed, the signal drops or
 * the phone restarts the process; a fix held only in memory is lost the moment
 * any of those happens. One JSON object per line, oldest first.
 */
final class TrackingStore {

    private static final String PREFS = "rider_tracking";
    private static final String KEY_ACTIVE = "active";
    private static final String KEY_API_URL = "api_url";
    private static final String KEY_TOKEN = "token";
    private static final String KEY_DAY = "day";
    private static final String KEY_ALERTS_SHOWN = "alerts_shown";
    private static final String QUEUE_FILE = "rider_pings.jsonl";

    /** A rider offline all day at one fix every 30 s is under 3,000; past this the oldest go. */
    static final int MAX_QUEUED = 5000;

    private final Context context;
    private final SharedPreferences prefs;

    TrackingStore(Context context) {
        this.context = context.getApplicationContext();
        this.prefs = this.context.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    boolean isActive() {
        return prefs.getBoolean(KEY_ACTIVE, false) && getToken() != null && getApiUrl() != null;
    }

    void start(String apiUrl, String token, String day) {
        prefs.edit()
            .putBoolean(KEY_ACTIVE, true)
            .putString(KEY_API_URL, apiUrl)
            .putString(KEY_TOKEN, token)
            .putString(KEY_DAY, day)
            .apply();
    }

    /** Ends the shift on this phone. Unsent fixes are kept so they can still go. */
    void stop() {
        prefs.edit().putBoolean(KEY_ACTIVE, false).apply();
    }

    /** Signing out: nothing of this person's may be sent afterwards. */
    void forget() {
        prefs.edit().clear().apply();
        synchronized (this) {
            //noinspection ResultOfMethodCallIgnored
            queueFile().delete();
        }
    }

    String getApiUrl() {
        return prefs.getString(KEY_API_URL, null);
    }

    String getToken() {
        return prefs.getString(KEY_TOKEN, null);
    }

    /** The local date the shift was started on (yyyy-MM-dd). */
    String getDay() {
        return prefs.getString(KEY_DAY, null);
    }

    /** Alerts this phone has shown and the server has not been told of yet. */
    synchronized List<String> shownAlerts() {
        return new ArrayList<>(prefs.getStringSet(KEY_ALERTS_SHOWN, Collections.emptySet()));
    }

    /** False when it was shown already. */
    synchronized boolean markShown(String id) {
        Set<String> ids = new HashSet<>(prefs.getStringSet(KEY_ALERTS_SHOWN, Collections.emptySet()));
        if (!ids.add(id)) return false;
        prefs.edit().putStringSet(KEY_ALERTS_SHOWN, ids).apply();
        return true;
    }

    /** The server knows about these now. */
    synchronized void forgetShown(List<String> told) {
        if (told.isEmpty()) return;
        Set<String> ids = new HashSet<>(prefs.getStringSet(KEY_ALERTS_SHOWN, Collections.emptySet()));
        ids.removeAll(told);
        prefs.edit().putStringSet(KEY_ALERTS_SHOWN, ids).apply();
    }

    synchronized void append(JSONObject fix) {
        List<String> lines = readLines();
        lines.add(fix.toString());
        int overflow = lines.size() - MAX_QUEUED;
        writeLines(overflow > 0 ? lines.subList(overflow, lines.size()) : lines);
    }

    /** Up to {@code max} of the oldest unsent fixes, oldest first. */
    synchronized List<JSONObject> peek(int max) {
        List<JSONObject> out = new ArrayList<>();
        for (String line : readLines()) {
            if (out.size() >= max) break;
            try {
                out.add(new JSONObject(line));
            } catch (Exception ignored) {
                // A torn line from a crash mid-write: skip it rather than stall the queue.
            }
        }
        return out;
    }

    /** Drop the {@code count} oldest lines, once they have been sent (or refused for good). */
    synchronized void drop(int count) {
        List<String> lines = readLines();
        writeLines(count >= lines.size() ? new ArrayList<>() : lines.subList(count, lines.size()));
    }

    synchronized int size() {
        return readLines().size();
    }

    private File queueFile() {
        return new File(context.getFilesDir(), QUEUE_FILE);
    }

    private List<String> readLines() {
        List<String> lines = new ArrayList<>();
        File f = queueFile();
        if (!f.exists()) return lines;
        try (BufferedReader r = new BufferedReader(new FileReader(f))) {
            String line;
            while ((line = r.readLine()) != null) {
                if (!line.trim().isEmpty()) lines.add(line);
            }
        } catch (IOException ignored) {
            // Unreadable queue: start again rather than stop tracking.
        }
        return lines;
    }

    private void writeLines(List<String> lines) {
        File tmp = new File(context.getFilesDir(), QUEUE_FILE + ".tmp");
        try (OutputStreamWriter w = new OutputStreamWriter(new FileOutputStream(tmp), StandardCharsets.UTF_8)) {
            for (String line : lines) {
                w.write(line);
                w.write('\n');
            }
        } catch (IOException e) {
            return;
        }
        //noinspection ResultOfMethodCallIgnored
        tmp.renameTo(queueFile());
    }
}
