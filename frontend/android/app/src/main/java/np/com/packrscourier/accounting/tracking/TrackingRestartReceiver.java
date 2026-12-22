package np.com.packrscourier.accounting.tracking;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

/**
 * Picks a shift back up after the phone restarts or the app is updated.
 *
 * Only a shift that was still on today: a phone switched on the next morning
 * does not start tracking until the rider opens the app. Android only lets this
 * start location tracking when the rider has allowed location "all the time";
 * without that, the start is refused quietly and tracking resumes the next time
 * the app is opened.
 */
public class TrackingRestartReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context context, Intent intent) {
        String action = intent.getAction();
        if (!Intent.ACTION_BOOT_COMPLETED.equals(action)
            && !Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)) {
            return;
        }
        TrackingStore store = new TrackingStore(context);
        if (!store.isActive() || !RiderTrackingService.today().equals(store.getDay())) {
            return;
        }
        try {
            RiderTrackingService.start(context);
        } catch (RuntimeException ignored) {
            // Not allowed from the background on this phone; the app will start it.
        }
    }
}
