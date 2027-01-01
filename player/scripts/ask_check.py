"""Plays fixtures/ask.catrobat (scripts/make_ask_fixture.py) in headless Chrome (cdp.py), leaves its question open for
three seconds, types the answer and presses Esc three times, which must not close it, and answers the question for a
spoken answer; the project itself asserts the answers and that the stage and its speech were paused.
Usage: python3 ask_check.py <chrome> <player url>#<project id>"""
import json
import sys
import time

from cdp import Chrome

RESULT = "document.body?.getAttribute('data-test-result')"


def wait_for(what, expression):
    end = time.monotonic() + 120
    while time.monotonic() < end:
        value = browser.evaluate(page, expression)
        if value:
            return value
        time.sleep(0.2)
    print(f"ask: timed out waiting for {what}")
    print("\n".join(browser.console[-20:]))
    sys.exit(1)


def press(key, code, **text):
    browser.send("Input.dispatchKeyEvent", page, type="keyDown", key=key, code=key, windowsVirtualKeyCode=code, **text)
    browser.send("Input.dispatchKeyEvent", page, type="keyUp", key=key, code=key, windowsVirtualKeyCode=code)


def wait_for_question(question):
    wait_for(f'"{question}"', f"document.querySelector('#player-ask[open] strong')?.textContent === {json.dumps(question)}")


chrome, url = sys.argv[1], sys.argv[2]
with Chrome(chrome, ["--window-size=480,800"]) as browser:
    page = browser.open()
    browser.send("Page.navigate", page, url=url)
    wait_for_question("What's your name?")
    time.sleep(3)
    browser.send("Input.insertText", page, text="Ann BC")
    for _ in range(3):  # Chrome lets a page cancel Esc only once in a row
        press("Escape", 27)
    press("Backspace", 8)
    press("Enter", 13, text="\r")
    wait_for_question("And your color?")
    browser.send("Input.insertText", page, text="Blue")
    press("Enter", 13, text="\r")
    result = wait_for("the result", RESULT)
    print(f"ask: {result}")
    sys.exit(0 if result.startswith("7777 ") else 1)
