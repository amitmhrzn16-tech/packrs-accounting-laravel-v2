package np.com.packrscourier.accounting;

import android.os.Bundle;

import com.getcapacitor.BridgeActivity;

import np.com.packrscourier.accounting.tracking.RiderTrackingPlugin;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        // Local plugins are registered before the bridge starts.
        registerPlugin(RiderTrackingPlugin.class);
        super.onCreate(savedInstanceState);
    }
}
