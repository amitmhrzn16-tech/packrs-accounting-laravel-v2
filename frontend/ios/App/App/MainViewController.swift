import Capacitor

/// Capacitor finds plugins that come as packages by itself. One that lives in
/// the app is registered here.
final class MainViewController: CAPBridgeViewController {
    override func capacitorDidLoad() {
        bridge?.registerPluginInstance(RiderTrackingPlugin())
    }
}
