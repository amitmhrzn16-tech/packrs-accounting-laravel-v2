import XCTest

final class InstallTests: XCTestCase {
    let safari = XCUIApplication(bundleIdentifier: "com.apple.mobilesafari")
    let home = XCUIApplication(bundleIdentifier: "com.apple.springboard")
    let web = XCUIApplication(bundleIdentifier: "com.apple.webapp")
    let out = "/tmp/shots"

    func shot(_ name: String) {
        try? XCUIScreen.main.screenshot().pngRepresentation.write(to: URL(fileURLWithPath: "\(out)/\(name).png"))
    }
    func note(_ s: String) { print("NOTE \(s)") }
    func dump(_ app: XCUIApplication, _ why: String) { print("DUMP \(why)\n\(app.debugDescription)\nENDDUMP") }

    @discardableResult
    func tap(_ app: XCUIApplication, _ labels: [String], wait: TimeInterval = 6) -> Bool {
        let p = NSPredicate(format: "label IN %@ OR identifier IN %@", labels, labels)
        let end = Date().addingTimeInterval(wait)
        while Date() < end {
            for q in [app.buttons, app.cells, app.collectionViews.buttons] {
                let e = q.matching(p).firstMatch
                if e.exists && e.isHittable { note("tap \(e.label)"); e.tap(); return true }
            }
            usleep(400_000)
        }
        // There, but something thinks it is covered: press the spot itself.
        for q in [app.buttons, app.cells, app.collectionViews.buttons] {
            let e = q.matching(p).firstMatch
            if e.exists && e.frame.width > 1 {
                note("press spot \(e.label)")
                e.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.5)).tap(); return true
            }
        }
        return false
    }

    func testInstall() throws {
        continueAfterFailure = true
        XCUIDevice.shared.system.open(URL(string: "http://localhost:8000/iphone")!)
        _ = safari.wait(for: .runningForeground, timeout: 30)
        sleep(4); shot("0-first")
        // Safari's own welcome, shown once on a new phone.
        let go = safari.buttons["Continue"].firstMatch
        if go.waitForExistence(timeout: 5) { note("welcome, hittable \(go.isHittable)"); go.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.5)).tap(); sleep(1) }
        if safari.keyboards.firstMatch.exists { note("address bar open"); safari.typeText("\n"); sleep(3) }
        XCTAssertTrue(safari.webViews.staticTexts["Install Packrs on an iPhone"].waitForExistence(timeout: 180))
        sleep(2); shot("1-steps"); dump(safari, "steps page")

        // Safari's own tip about the menu, also shown once.
        if safari.buttons["xmark.circle.fill"].firstMatch.exists { tap(safari, ["xmark.circle.fill"], wait: 3); sleep(1) }
        if !tap(safari, ["Share", "ShareButton"], wait: 3) {
            note("no share button in the bar")
            if !tap(safari, ["MoreMenuButton"], wait: 4) { dump(safari, "no menu button") }
            sleep(1); shot("2-menu"); dump(safari, "menu")
            if !tap(safari, ["Share", "ShareButton"], wait: 5) { dump(safari, "no share in menu") }
        }
        sleep(5); shot("3-share"); dump(safari, "share sheet")
        var added = false
        for i in 0..<5 {
            if tap(safari, ["Add to Home Screen"], wait: 2) { added = true; break }
            if i == 1 { tap(safari, ["View More"], wait: 1) }
            safari.swipeUp()
        }
        if !added { dump(safari, "no add to home screen"); shot("3-share-fail"); XCTFail("no Add to Home Screen"); return }
        let addButton = safari.navigationBars.buttons["Add"].firstMatch
        for _ in 0..<45 where !(addButton.exists && addButton.isEnabled) { sleep(2) }
        sleep(3); shot("4-add"); note("Add ready: \(addButton.exists && addButton.isEnabled)")
        note("switch shown: \(safari.switches.firstMatch.exists) value \(safari.switches.firstMatch.exists ? String(describing: safari.switches.firstMatch.value) : "-")")
        note("name: \(safari.textFields.firstMatch.exists ? String(describing: safari.textFields.firstMatch.value) : "-")")
        if addButton.exists { addButton.tap() } else if !tap(safari, ["Add"]) { dump(safari, "no Add"); XCTFail("no Add"); return }
        for _ in 0..<20 where addButton.exists { sleep(1) }
        sleep(4)
        XCUIDevice.shared.press(.home); sleep(2)
        let icon = home.icons["Packrs"].firstMatch
        for _ in 0..<4 where !(icon.exists && icon.isHittable) { home.swipeLeft(); sleep(1) }
        shot("5-home")
        guard icon.exists else { dump(home, "no icon"); XCTFail("no icon"); return }
        icon.tap(); sleep(15); shot("6-open")
        note("web app state \(web.state.rawValue)")
        let email = web.webViews.textFields.firstMatch
        guard email.waitForExistence(timeout: 240) else { dump(web, "no sign-in field"); XCTFail("no sign-in"); return }
        // Password first: the keyboard covers it once the e-mail field is open.
        let pass = web.webViews.secureTextFields.firstMatch
        pass.tap(); sleep(3); web.typeText("RiderPass!234"); sleep(1); shot("6-password")
        email.tap(); sleep(3); web.typeText("ravi@example.test"); sleep(1); shot("6-sign-in")
        note("typed: \(String(describing: email.value)) / \(String(describing: pass.value))")
        web.typeText("\n")
        sleep(8)
        // The question can take a while on a slow Mac.
        var asked = 0
        for _ in 0..<40 where asked < 2 {
            for who in [home, web] {
                for l in ["Allow While Using App", "Allow"] {
                    let q = who.alerts.buttons[l].firstMatch
                    if q.exists { note("prompt \(who.alerts.firstMatch.label) -> \(l)"); q.tap(); asked += 1; sleep(3) }
                }
            }
            sleep(3)
        }
        sleep(4); shot("7-signed-in")
        note("page: " + web.webViews.staticTexts.allElementsBoundByIndex.prefix(25).map { $0.label }.joined(separator: " | "))
        print("MARK open"); mark("open"); sleep(50)
        mark("home"); XCUIDevice.shared.press(.home); sleep(70)
        mark("back"); icon.tap(); sleep(50); shot("8-back")
        mark("killed"); web.terminate(); sleep(5)
        icon.tap()
        for _ in 0..<60 where !(web.webViews.staticTexts["Rider Portal"].exists || web.webViews.secureTextFields.firstMatch.exists) { sleep(2) }
        sleep(3); shot("9-reopened")
        note("reopened: portal \(web.webViews.staticTexts["Rider Portal"].exists), sign-in \(web.webViews.secureTextFields.firstMatch.exists)")
        mark("end")
    }

    func mark(_ s: String) {
        let sem = DispatchSemaphore(value: 0)
        URLSession.shared.dataTask(with: URL(string: "http://localhost:8000/robots.txt?mark=\(s)")!) { _, _, _ in sem.signal() }.resume()
        _ = sem.wait(timeout: .now() + 5)
        note("mark \(s) \(Date())")
    }
}
