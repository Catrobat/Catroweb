"""Builds player/fixtures/ask.catrobat for scripts/ask_check.py. Usage: python3 make_ask_fixture.py <out>

One script asks "What's your name?" after 0.2 s, asserts that the answer is "Ann B", asks "And your color?" for a
spoken answer, asserts that it is "Blue" and, 0.2 s later, that "late" is still 0, and finishes. Another sets "late" to 1
after "speak Hello and wait" (2.1 s without voices): that the stage and the time of the speech pause while the question
is open keeps it at 0."""
import sys
import zipfile


def brick(type_, number, formulas=(), inside=""):
    formulas = "".join(f'<formula category="{category}"><type>{kind}</type><value>{value}</value></formula>'
                       for category, kind, value in formulas)
    formulas = f"<formulaList>{formulas}</formulaList>" if formulas else ""
    return (f'<brick type="{type_}"><brickId>00000000-0000-4000-8000-0000000000d{number}</brickId>'
            f"<commentedOut>false</commentedOut>{formulas}{inside}</brick>")


def variable(name, number):
    return ('<userVariable type="UserVariable" serialization="custom"><userVariable><default><initialIndex>0</initialIndex>'
            f"<deviceValueKey>00000000-0000-4000-8000-0000000000e{number}</deviceValueKey><name>{name}</name></default>"
            "</userVariable></userVariable>")


def script(number, bricks):
    return (f'<script type="StartScript" posX="0.0" posY="0.0"><brickList>{bricks}</brickList>'
            f"<commentedOut>false</commentedOut><scriptId>00000000-0000-4000-8000-0000000000f{number}</scriptId></script>")


def equals(number, name, kind, value):
    return brick("AssertEqualsBrick", number, [("ASSERT_EQUALS_ACTUAL", "USER_VARIABLE", name),
                                               ("ASSERT_EQUALS_EXPECTED", kind, value)])


def wait(number):
    return brick("WaitBrick", number, [("TIME_TO_WAIT_IN_SECONDS", "NUMBER", "0.2")])


asks = (wait(6) + brick("AskBrick", 0, [("ASK_QUESTION", "STRING", "What's your name?")], variable("answer", 0))
        + equals(1, "answer", "STRING", "Ann B")
        + brick("AskSpeechBrick", 8, [("ASK_SPEECH_QUESTION", "STRING", "And your color?")],
                '<userVariable reference="../../brick[2]/userVariable"/>')
        + equals(9, "answer", "STRING", "Blue") + wait(7) + equals(2, "late", "NUMBER", "0") + brick("FinishStageBrick", 3))
late = (brick("SpeakAndWaitBrick", 4, [("SPEAK", "STRING", "Hello")])
        + brick("SetVariableBrick", 5, [("VARIABLE", "NUMBER", "1")], variable("late", 1)))
code = f"""<?xml version="1.0" encoding="UTF-8" standalone="yes" ?>
<program><header><applicationName>Pocket Code</applicationName><catrobatLanguageVersion>1.11</catrobatLanguageVersion>
<isCastProject>false</isCastProject><landscapeMode>false</landscapeMode><platform>Android</platform>
<programName>Ask</programName><scenesEnabled>true</scenesEnabled><screenHeight>800</screenHeight>
<screenMode>STRETCH</screenMode><screenWidth>480</screenWidth></header><settings/>
<scenes><scene><name>Scene (1)</name><objectList><object type="Sprite" name="Background"><lookList/><soundList/>
<scriptList>{script(0, asks)}{script(1, late)}</scriptList><nfcTagList/><userVariables>
<userVariable reference="../../scriptList/script/brickList/brick[2]/userVariable"/>
<userVariable reference="../../scriptList/script[2]/brickList/brick[2]/userVariable"/>
</userVariables><userLists/><userDefinedBrickList/></object></objectList></scene></scenes>
<programVariableList/><programListOfLists/><programMultiplayerVariableList/></program>
"""
with zipfile.ZipFile(sys.argv[1], "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("code.xml", code)
