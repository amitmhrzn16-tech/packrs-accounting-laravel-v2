import CoreLocation
import Foundation
import UIKit

/// Keeps a rider's location going to Packrs for the length of their shift,
/// with the app open, in the background, or with the screen locked.
///
/// The iPhone twin of Android's RiderTrackingService: the same endpoint, the
/// same format, the same rules for when a shift is over. Fixes are written to
/// the phone before they are sent and removed only once the server has them, so
/// a dead zone delays them rather than losing them.
///
/// What iOS allows, which Android does not limit in the same way:
///  - Updates started while the app is open carry on in the background. iOS
///    shows its own location mark the whole time.
///  - If the app is closed altogether, iOS gives precise updates back only when
///    the app runs again. With "Always" allowed it is woken by a move of about
///    500 m and starts them again by itself. With "While Using", the rider has
///    to open the app.
final class RiderTracker: NSObject, CLLocationManagerDelegate {

    static let shared = RiderTracker()

    /// One fix every 30 s, moving or not, so a rider standing still shows as live.
    private static let interval: TimeInterval = 28
    private static let sendAtCount = 4
    private static let sendEvery: TimeInterval = 60
    /// The server takes up to 500 a request; smaller batches finish on a weak signal.
    private static let batch = 200

    private let manager = CLLocationManager()
    private let store = TrackingStore()
    private let session: URLSession = {
        let c = URLSessionConfiguration.ephemeral
        c.timeoutIntervalForRequest = 20
        return URLSession(configuration: c)
    }()

    private var updating = false
    private var lastFix = Date.distantPast
    private var lastSend = Date.distantPast
    private var sending = false
    private var onDecision: ((Bool) -> Void)?

    override private init() {
        super.init()
        manager.delegate = self
        manager.desiredAccuracy = kCLLocationAccuracyNearestTenMeters
        manager.distanceFilter = kCLDistanceFilterNone
        manager.activityType = .otherNavigation
        manager.pausesLocationUpdatesAutomatically = false
    }

    // MARK: What the app asks for (always on the main thread)

    /// Start (or keep) tracking. Calls back with false when the rider refuses.
    func start(apiUrl: String, token: String, done: @escaping (Bool) -> Void) {
        store.start(apiUrl: apiUrl, token: token, day: Self.today())
        switch manager.authorizationStatus {
        case .authorizedAlways, .authorizedWhenInUse:
            begin()
            done(true)
        case .notDetermined:
            onDecision?(false)
            onDecision = done
            manager.requestWhenInUseAuthorization()
        default:
            store.stop()
            done(false)
        }
    }

    /// Check-out. Unsent fixes are kept and get one last try.
    func stop() {
        endUpdates()
        store.stop()
        send()
    }

    /// Sign-out, or a sign-in the server no longer accepts: keep nothing.
    func forget() {
        endUpdates()
        store.forget()
    }

    /// Pick a shift back up when the app starts, including when iOS starts it in
    /// the background. A shift belongs to the day it began on.
    func resume() {
        guard store.isActive else { return }
        guard store.day == Self.today() else {
            stop()
            return
        }
        if allowed { begin() }
    }

    func requestAlways() {
        switch manager.authorizationStatus {
        case .authorizedAlways:
            return
        case .authorizedWhenInUse where !store.askedAlways:
            // iOS shows this question once. After that only Settings can change it.
            store.askedAlways = true
            manager.requestAlwaysAuthorization()
        default:
            Self.openSettings()
        }
    }

    var status: [String: Any] {
        [
            "active": store.isActive && allowed,
            "queued": store.count,
            "location": allowed,
            "background": manager.authorizationStatus == .authorizedAlways,
            // Android's battery saver and notification switches have no
            // counterpart that stops location here.
            "batteryUnrestricted": true,
            "notifications": true,
        ]
    }

    static func openSettings() {
        if let url = URL(string: UIApplication.openSettingsURLString) {
            UIApplication.shared.open(url)
        }
    }

    // MARK: Location

    private var allowed: Bool {
        let s = manager.authorizationStatus
        return s == .authorizedAlways || s == .authorizedWhenInUse
    }

    private func begin() {
        if !updating {
            updating = true
            manager.allowsBackgroundLocationUpdates = true
            manager.showsBackgroundLocationIndicator = true
            manager.startUpdatingLocation()
        }
        if manager.authorizationStatus == .authorizedAlways {
            manager.startMonitoringSignificantLocationChanges()
        }
        send()
    }

    private func endUpdates() {
        updating = false
        manager.stopUpdatingLocation()
        manager.stopMonitoringSignificantLocationChanges()
        manager.allowsBackgroundLocationUpdates = false
    }

    func locationManagerDidChangeAuthorization(_ manager: CLLocationManager) {
        guard manager.authorizationStatus != .notDetermined else { return }
        let decision = onDecision
        onDecision = nil
        if allowed {
            if store.isActive && store.day == Self.today() { begin() }
        } else if store.isActive {
            endUpdates()
            store.stop()
        }
        decision?(allowed)
    }

    func locationManager(_ manager: CLLocationManager, didUpdateLocations locations: [CLLocation]) {
        guard store.isActive else { return }
        guard store.day == Self.today() else {
            // A rider who never checks out is not tracked through the night.
            stop()
            return
        }
        guard let fix = locations.last, fix.horizontalAccuracy >= 0,
              Date().timeIntervalSince(lastFix) >= Self.interval else { return }
        lastFix = Date()
        store.append([
            "lat": fix.coordinate.latitude,
            "lng": fix.coordinate.longitude,
            "accuracy": fix.horizontalAccuracy,
            "recorded_at": Self.iso.string(from: fix.timestamp),
        ])
        if store.count >= Self.sendAtCount || Date().timeIntervalSince(lastSend) >= Self.sendEvery {
            send()
        }
    }

    func locationManager(_ manager: CLLocationManager, didFailWithError error: Error) {
        // No position for the moment. iOS keeps trying.
    }

    // MARK: Sending

    /// Send what is waiting, oldest first, until none is left or the server
    /// cannot be reached.
    private func send() {
        guard !sending else { return }
        sending = true
        lastSend = Date()
        var task = UIBackgroundTaskIdentifier.invalid
        task = UIApplication.shared.beginBackgroundTask {
            UIApplication.shared.endBackgroundTask(task)
            task = .invalid
        }
        drain(rounds: 50) {
            self.sending = false
            if task != .invalid { UIApplication.shared.endBackgroundTask(task) }
        }
    }

    private func drain(rounds: Int, done: @escaping () -> Void) {
        let batch = store.peek(Self.batch)
        guard rounds > 0, !batch.isEmpty, let api = store.apiUrl, let token = store.token,
              let url = URL(string: api + "/rider/attendance/location"),
              let body = try? JSONSerialization.data(withJSONObject: ["pings": batch]) else {
            done()
            return
        }
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.httpBody = body
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")

        session.dataTask(with: request) { data, response, _ in
            DispatchQueue.main.async {
                guard let code = (response as? HTTPURLResponse)?.statusCode else {
                    done() // No signal or no server: keep everything, try again later.
                    return
                }
                // Signed out, or somebody else signed in, while this was on its way.
                guard self.store.token == token else {
                    done()
                    return
                }
                let answer = data.flatMap { try? JSONSerialization.jsonObject(with: $0) } as? [String: Any]
                switch code {
                case 200..<300:
                    self.store.drop(batch.count)
                    if answer?["checked_out"] as? Bool == true {
                        self.endUpdates()
                        self.store.stop()
                    }
                    self.drain(rounds: rounds - 1, done: done)
                case 401, 403:
                    self.forget()
                    done()
                case 422 where answer?["has_left"] as? Bool == true:
                    self.forget()
                    done()
                case 408, 429, 500...:
                    done()
                default:
                    // The server will never take this batch. Drop it, so one bad
                    // fix cannot hold up a day of good ones.
                    self.store.drop(batch.count)
                    self.drain(rounds: rounds - 1, done: done)
                }
            }
        }.resume()
    }

    // MARK: Dates

    private static let iso: ISO8601DateFormatter = {
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime]
        return f
    }()

    static func today() -> String {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.calendar = Calendar(identifier: .gregorian)
        f.dateFormat = "yyyy-MM-dd"
        return f.string(from: Date())
    }
}

/// What tracking needs to outlive the app: whether a shift is on, where to send
/// fixes and as whom, and the fixes not yet sent. Files rather than memory,
/// because iOS can end the app at any time. Used on the main thread only.
private final class TrackingStore {

    private struct State: Codable {
        var active = false
        var apiUrl: String?
        var token: String?
        var day: String?
        var askedAlways = false
    }

    /// A rider offline all day at one fix every 30 s is under 3,000; past this the oldest go.
    private static let maxQueued = 5000

    private let stateFile: URL
    private let queueFile: URL
    private var state: State
    private var queue: [[String: Any]]

    init() {
        var dir = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
            .appendingPathComponent("RiderTracking", isDirectory: true)
        try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
        // The rider's sign-in and route stay on this phone, out of its backups.
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        try? dir.setResourceValues(values)

        stateFile = dir.appendingPathComponent("state.json")
        queueFile = dir.appendingPathComponent("pings.json")
        state = (try? Data(contentsOf: stateFile)).flatMap { try? JSONDecoder().decode(State.self, from: $0) } ?? State()
        queue = (try? Data(contentsOf: queueFile))
            .flatMap { try? JSONSerialization.jsonObject(with: $0) } as? [[String: Any]] ?? []
    }

    var isActive: Bool { state.active && state.token != nil && state.apiUrl != nil }
    var apiUrl: String? { state.apiUrl }
    var token: String? { state.token }
    var day: String? { state.day }
    var count: Int { queue.count }

    var askedAlways: Bool {
        get { state.askedAlways }
        set { state.askedAlways = newValue; saveState() }
    }

    func start(apiUrl: String, token: String, day: String) {
        // Another rider on the same phone must not send this one's route as theirs.
        if let old = state.token, old != token { queue = []; saveQueue() }
        state.active = true
        state.apiUrl = apiUrl.hasSuffix("/") ? String(apiUrl.dropLast()) : apiUrl
        state.token = token
        state.day = day
        saveState()
    }

    func stop() {
        state.active = false
        saveState()
    }

    func forget() {
        state = State(askedAlways: state.askedAlways)
        queue = []
        saveState()
        saveQueue()
    }

    func append(_ fix: [String: Any]) {
        queue.append(fix)
        if queue.count > Self.maxQueued { queue.removeFirst(queue.count - Self.maxQueued) }
        saveQueue()
    }

    func peek(_ max: Int) -> [[String: Any]] { Array(queue.prefix(max)) }

    func drop(_ count: Int) {
        queue.removeFirst(min(count, queue.count))
        saveQueue()
    }

    // Readable once the phone has been unlocked after a restart, because fixes
    // are written while it is locked in a pocket.
    private static let options: Data.WritingOptions = [.atomic, .completeFileProtectionUntilFirstUserAuthentication]

    private func saveState() {
        try? JSONEncoder().encode(state).write(to: stateFile, options: Self.options)
    }

    private func saveQueue() {
        try? JSONSerialization.data(withJSONObject: queue).write(to: queueFile, options: Self.options)
    }
}
