"""Hosted CI only: standard-library W3C WebDriver client, isolated test account."""
import json
import os
import subprocess
import time
import urllib.request

BASE = "http://127.0.0.1:9515"
APP = "http://127.0.0.1:18871"
driver = subprocess.Popen(["chromedriver", "--port=9515", "--allowed-ips=127.0.0.1"],
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
session = None

def call(method, path, data=None):
    req = urllib.request.Request(BASE + path, method=method,
                                 data=None if data is None else json.dumps(data).encode(),
                                 headers={"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=120) as res:
        return json.load(res)["value"]

try:
    for _ in range(40):
        try:
            call("GET", "/status")
            break
        except OSError:
            time.sleep(.25)
    session = call("POST", "/session", {"capabilities": {"alwaysMatch": {
        "browserName": "chrome", "goog:chromeOptions": {
            "binary": "/usr/bin/google-chrome", "args": ["--headless=new", "--disable-dev-shm-usage", "--window-size=1440,1000"]
        }}}})["sessionId"]
    prefix = "/session/" + session
    def execute(script, *args):
        return call("POST", prefix + "/execute/sync", {"script": script, "args": list(args)})
    def visit(path):
        call("POST", prefix + "/url", {"url": APP + path})
    def element(selector):
        return call("POST", prefix + "/element", {"using": "css selector", "value": selector})["element-6066-11e4-a52e-4f735466cecf"]
    def click(selector):
        call("POST", prefix + "/element/" + element(selector) + "/click", {})
    def fill(selector, value):
        call("POST", prefix + "/element/" + element(selector) + "/value", {"text": value})
    def wait_js(script):
        for _ in range(100):
            value = execute(script)
            if value:
                return value
            time.sleep(.2)
        raise AssertionError("Browser condition not met: " + script)

    visit("/ii/login")
    fill("#ii-email", "browser@example.test")
    fill("#ii-password", os.environ["II_TEST_PASSWORD"])
    click("button[type=submit]")
    wait_js("return location.pathname.includes('/dashboard')")
    visit("/ii/global-market")
    assert execute("return !document.querySelector('#gm-store-file') && !document.querySelector('#gm-acquire-identity')")
    click('.gm-nav a[href$="tab=watchlist"]')
    wait_js("return document.querySelector('.gm-nav a[aria-current=page]').textContent==='Watchlist'")
    click('.gm-nav a[href$="tab=data"]')
    wait_js("return !!document.querySelector('#gm-store-file')")
    click('.gm-nav a[href$="tab=history"]')
    wait_js("return !!document.querySelector('#gm-acquire-identity')")
    click('form[action$="/global-market/acquire"] input[name=rights]')
    click('form[action$="/global-market/acquire"] button')
    wait_js("return document.querySelector('#gm-close-line')?.getAttribute('points')?.split(' ').length===250")
    assert "2025-08-22" in execute("return document.querySelector('#gm-readout').textContent")
    execute("const e=document.querySelector('#gm-window');e.value='20';e.dispatchEvent(new Event('change',{bubbles:true}));")
    assert execute("return document.querySelector('#gm-close-line').getAttribute('points').split(' ').length") == 20
    click("#gm-ma20")
    assert execute("return document.querySelector('#gm-ma20-line').getAttribute('points')") == ""
    execute("const e=document.querySelector('#gm-point');e.value='0';e.dispatchEvent(new Event('input',{bubbles:true}));")
    assert "2025-08-22" not in execute("return document.querySelector('#gm-readout').textContent")
    call("POST", prefix + "/window/rect", {"width": 390, "height": 844})
    assert execute("return document.documentElement.scrollWidth <= innerWidth + 2")
    assert execute("return !!document.querySelector('#gm-chart-svg').getScreenCTM()")
    print("II_GLOBAL_CHROMIUM_CHART_INTERACTION=PASS")
    click('.gm-nav a[href$="tab=screener"]')
    wait_js("return !!document.querySelector('#gm-filter')")
    # The shared authenticated throttle is preserved; wait for its real window.
    time.sleep(61)
    click('form[action$="/global-market/screen"] input[name=rights]')
    click('form[action$="/global-market/screen"] button')
    wait_js("return document.body.innerText.includes('5 dari 5 seri berhasil diperiksa')")
    print("II_GLOBAL_LIVE_ARCHIVE_SCREEN=PASS")
    print("II_RESEARCH_WORKSPACE_NAVIGATION=PASS")
finally:
    if session:
        try:
            call("DELETE", "/session/" + session)
        except Exception:
            pass
    driver.terminate()
    driver.wait(timeout=10)
