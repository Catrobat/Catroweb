"""Plays Catroid's bricks in headless Chrome (cdp.py), each in a sprite of its own that notes its brick's name once the
script gets past it, and compares what is missing with STOPS: a brick that the browser cannot run may stop its own
script, never the other ones. New bricks of Catroid are checked too, as the list comes from its source.

  bricks_check.py project <Catroid's bricks folder> <code.xml to write>
  bricks_check.py play <chrome> <player url>#<project id> <that code.xml>"""
import re
import sys
import time
from pathlib import Path

from cdp import Chrome

# Need what a browser lacks (speech recognition, face recognition), or wait for the Pocket Paint app or an idle stage.
STOPS = {"StartListening", "FaceNameTrain", "PaintNewLook", "EditLook", "WaitTillIdle"}
# Robots and drones, parts of other bricks, and bricks that end the script or the stage or wait for an answer.
SKIP = re.compile("Arduino|Drone|JumpingSumo|Lego|Phiro|Raspi|Nfc|When|Receiver|Else|End|Assert|Finish|Exit|Stop(This)?Script|"
                  "Scene|Report|DeleteThisClone|Until|Forever|Parameterized|UserDefined|EmptyEvent|Ask")
TEXTS = re.compile("COLOR|NOTE|SPEAK|STRING|.*(URL|REQUEST|CSV|FILENAME)")  # fields that take a text, not a number
CHOICES = {"GoTo": "<spinnerSelection>81</spinnerSelection>"}  # a random position; the app always saves one
NAME = re.compile(r"(\w+)Brick\.(?:java|kt)")


def brick(type_, formulas="", rest=""):
    brick.number += 1
    formulas = f"<formulaList>{formulas}</formulaList>" if formulas else ""
    return (f'<brick type="{type_}Brick"><brickId>00000000-0000-4000-8000-{brick.number:012x}</brickId>'
            f"<commentedOut>false</commentedOut>{formulas}{rest}</brick>")


brick.number = 0


def formula(category, kind, value):
    return f'<formula category="{category}"><type>{kind}</type><value>{value}</value></formula>'


def wait(seconds):
    return brick("Wait", formula("TIME_TO_WAIT_IN_SECONDS", "NUMBER", seconds))


def sprite(name, bricks):
    return (f'<object type="Sprite" name="{name}"><lookList/><soundList/><scriptList><script type="StartScript" posX="0.0" '
            f'posY="0.0"><brickList>{bricks}</brickList><commentedOut>false</commentedOut><scriptId>00000000-0000-4000-9000-'
            f"{brick.number:012x}</scriptId></script></scriptList><nfcTagList/><userVariables/><userLists/>"
            "<userDefinedBrickList/></object>")


def read_bricks(folder):
    """The bricks that can be added to a script, with their formula fields and those of the classes they extend."""
    sources = {match[1]: path.read_text(encoding="utf-8") for path in sorted(Path(folder).iterdir())
               if (match := NAME.fullmatch(path.name))}

    def fields(name):
        if name not in sources:
            return []
        parent = re.search(r"class \w+(?:[^{]*?extends |[^{]*?\)\s*:\s*|\s*:\s*)(\w+)Brick\b", sources[name])
        return re.findall(r"addAllowedBrickField\(\s*(?:Brick\.)?(?:BrickField\.)?([A-Z_\d]+)\s*,", sources[name]) + (
            fields(parent[1]) if parent else [])

    return {name: dict.fromkeys(fields(name)) for name, source in sources.items()
            if not SKIP.search(name) and not re.search(r"\b(abstract class|interface) \w+Brick\b", source)}


def project(bricks):
    first = "object[2]/scriptList/script/brickList/brick[3]/userVariable"  # where the variable "passed" is written out
    variable = ('<userVariable type="UserVariable" serialization="custom"><userVariable><default><initialIndex>0</initialIndex>'
                "<deviceValueKey>00000000-0000-4000-8000-0000000000e0</deviceValueKey><name>passed</name></default>"
                "</userVariable></userVariable>")
    sprites = ""
    for name, fields in bricks.items():
        values = "".join(formula(f, "STRING", "#ff0000") if TEXTS.fullmatch(f) else formula(f, "NUMBER", 1) for f in fields)
        passed = ('<formula category="VARIABLE"><leftChild><type>USER_VARIABLE</type><value>passed</value></leftChild><rightChild>'
                  f"<type>STRING</type><value>,{name}</value></rightChild><type>FUNCTION</type><value>JOIN</value></formula>")
        sprites += sprite(name, wait(0.3) + brick(name, values, CHOICES.get(name, "")) + brick("SetVariable", passed, variable))
        variable = f'<userVariable reference="../../../../../../{first}"/>'
    # The assertion always fails: its message is how the page gets the variable
    end = wait(6) + brick("AssertEquals", formula("ASSERT_EQUALS_ACTUAL", "USER_VARIABLE", "passed")
                          + formula("ASSERT_EQUALS_EXPECTED", "STRING", ""))
    return f"""<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program><header><applicationName>Pocket Code</applicationName><catrobatLanguageVersion>1.11</catrobatLanguageVersion>
<isCastProject>false</isCastProject><landscapeMode>false</landscapeMode><platform>Android</platform>
<programName>Bricks</programName><scenesEnabled>true</scenesEnabled><screenHeight>800</screenHeight>
<screenMode>STRETCH</screenMode><screenWidth>480</screenWidth></header><settings/>
<scenes><scene><name>Scene (1)</name><objectList>{sprite("Background", end)}{sprites}</objectList></scene></scenes>
<programVariableList><userVariable reference="../../scenes/scene/objectList/{first}"/></programVariableList>
<programListOfLists/><programMultiplayerVariableList/></program>
"""


def play(chrome, url, code):
    bricks = set(re.findall(r'<object type="Sprite" name="(\w+)"', Path(code).read_text(encoding="utf-8"))) - {"Background"}
    with Chrome(chrome, ["--window-size=480,800"]) as browser:
        page = browser.open()
        browser.send("Page.navigate", page, url=url)
        end = time.monotonic() + 120
        result = None
        while not result and time.monotonic() < end:
            time.sleep(0.5)
            result = browser.evaluate(page, "document.body?.getAttribute('data-test-result')")
        actual = re.search(r"actual:\s*<([^>]*)>", result or "")
        if not actual:
            print("bricks: the stage stopped", result, *browser.console[-10:], sep="\n")
            return 1
    missing = bricks - set(actual[1].split(","))
    print(f"bricks: {len(bricks - missing)} of {len(bricks)} ran")
    for name in sorted(missing ^ (STOPS & bricks)):
        print(f"bricks: {name} {'stopped its script' if name in missing else 'runs now, remove it from STOPS'}")
    return int(missing != STOPS & bricks)


if sys.argv[1] == "project":
    Path(sys.argv[3]).write_text(project(read_bricks(sys.argv[2])), encoding="utf-8")
else:
    sys.exit(play(*sys.argv[2:]))
