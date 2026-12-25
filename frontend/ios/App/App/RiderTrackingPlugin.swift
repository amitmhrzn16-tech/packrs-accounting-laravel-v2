import Capacitor

/// The web app's handle on `RiderTracker`. Same name and methods as the Android
/// plugin, so `src/lib/riderTracking.ts` works on both without knowing which.
@objc(RiderTrackingPlugin)
final class RiderTrackingPlugin: CAPPlugin, CAPBridgedPlugin {
    let identifier = "RiderTrackingPlugin"
    let jsName = "RiderTracking"
    let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "start", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "stop", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "status", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "requestBackgroundLocation", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "requestUnrestrictedBattery", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "openSettings", returnType: CAPPluginReturnPromise),
    ]

    // Capacitor calls plugins off the main thread; location wants to be on it.
    private func reply(_ call: CAPPluginCall, after act: @escaping () -> Void = {}) {
        DispatchQueue.main.async {
            act()
            call.resolve(RiderTracker.shared.status)
        }
    }

    @objc func start(_ call: CAPPluginCall) {
        guard let apiUrl = call.getString("apiUrl"), let token = call.getString("token"), !token.isEmpty else {
            call.reject("apiUrl and token are required")
            return
        }
        DispatchQueue.main.async {
            RiderTracker.shared.start(apiUrl: apiUrl, token: token) { allowed in
                if allowed {
                    call.resolve(RiderTracker.shared.status)
                } else {
                    call.reject("Location permission was not given.", "denied")
                }
            }
        }
    }

    @objc func stop(_ call: CAPPluginCall) {
        let forget = call.getBool("forget", false)
        reply(call) { forget ? RiderTracker.shared.forget() : RiderTracker.shared.stop() }
    }

    @objc func status(_ call: CAPPluginCall) { reply(call) }

    @objc func requestBackgroundLocation(_ call: CAPPluginCall) {
        reply(call) { RiderTracker.shared.requestAlways() }
    }

    /// Nothing to ask for on an iPhone; it answers so the shared screen works.
    @objc func requestUnrestrictedBattery(_ call: CAPPluginCall) { reply(call) }

    @objc func openSettings(_ call: CAPPluginCall) { reply(call) { RiderTracker.openSettings() } }
}
