import XCTest

final class AppTests: XCTestCase {
    let app = XCUIApplication(bundleIdentifier: "np.com.packrscourier.accounting")
    let home = XCUIApplication(bundleIdentifier: "com.apple.springboard")

    func shot(_ name: String) {
        try? XCUIScreen.main.screenshot().pngRepresentation.write(to: URL(fileURLWithPath: "/tmp/shots/\(name).png"))
    }
    func note(_ s: String) { print("NOTE \(s)") }
    func dump(_ a: XCUIApplication, _ why: String) { print("DUMP \(why)\n\(a.debugDescription)\nENDDUMP") }
    func words() -> String { app.webViews.staticTexts.allElementsBoundByIndex.prefix(45).map { $0.label }.joined(separator: " | ") }
    func mark(_ s: String) {
        let sem = DispatchSemaphore(value: 0)
        URLSession.shared.dataTask(with: URL(string: "http://localhost:8000/robots.txt?mark=\(s)")!) { _, _, _ in sem.signal() }.resume()
        _ = sem.wait(timeout: .now() + 5); note("mark \(s) \(Date())")
    }
    func answer(_ labels: [String], wait: TimeInterval) {
        for l in labels {
            let b = home.alerts.buttons[l].firstMatch
            if b.waitForExistence(timeout: wait) { note("prompt: \(home.alerts.firstMatch.label) -> \(l)"); b.tap(); sleep(2); return }
        }
    }

    func testShift() throws {
        continueAfterFailure = true
        app.launch()
        let pass = app.webViews.secureTextFields.firstMatch
        guard pass.waitForExistence(timeout: 180) else { shot("n1-open"); dump(app, "no sign-in"); XCTFail("no sign-in"); return }
        sleep(3); shot("n1-open"); note("sign-up link shown: \(app.webViews.links["Create one"].exists)")
        pass.tap(); sleep(3); app.typeText("RiderPass!234"); sleep(1)
        app.webViews.textFields.firstMatch.tap(); sleep(3); app.typeText("ravi@example.test"); sleep(1); shot("n2-typed")
        app.typeText("\n"); sleep(8)
        shot("n3-prompt")
        answer(["Allow While Using App"], wait: 20)
        sleep(6); shot("n4-signed-in"); note("page: " + words())
        guard !pass.exists else { XCTFail("not signed in"); return }
        mark("open"); sleep(70)
        mark("background"); XCUIDevice.shared.press(.home); sleep(5); shot("n5-background"); sleep(95)
        mark("back"); app.activate(); sleep(5)
        app.webViews.buttons["Open menu"].firstMatch.tap(); sleep(2); shot("n6-menu")
        app.webViews.links["Attendance"].firstMatch.tap(); sleep(6); shot("n7-attendance"); note("attendance: " + words())
        let always = app.webViews.buttons["Allow location all the time"].firstMatch
        if always.exists { always.tap(); sleep(3); shot("n8-always"); answer(["Change to Always Allow"], wait: 10) } else { note("no always button") }
        sleep(5)
        mark("closed"); app.terminate(); sleep(100)
        note("state after close \(app.state.rawValue)")
        mark("reopened"); app.activate()
        let portal = app.webViews.staticTexts["Rider Portal"].firstMatch
        for _ in 0..<60 where !(portal.exists || pass.exists) { sleep(2) }
        sleep(3); shot("n9-reopened"); note("reopened: portal \(portal.exists), sign-in \(pass.exists)")
        guard portal.exists else { XCTFail("signed out"); return }
        app.webViews.buttons["Open menu"].firstMatch.tap(); sleep(2)
        app.webViews.links["Attendance"].firstMatch.tap(); sleep(6)
        app.webViews.buttons["Check out"].firstMatch.tap(); sleep(4); shot("n10-check-out")
        for who in [home, app] where who.alerts.firstMatch.exists {
            note("prompt at check-out: \(who.alerts.firstMatch.label)"); who.alerts.buttons["Allow"].firstMatch.tap()
        }
        sleep(25); shot("n11-checked-out"); note("after: " + words())
        mark("checked-out"); sleep(75); mark("end")
    }
}
