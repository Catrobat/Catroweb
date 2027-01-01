"""Builds player/fixtures/sound-play-and-wait.catrobat from Catroid's catrobatTests/bricks/looks/testSetTransparency.catrobat.
Usage: python3 make_sound_fixture.py <testSetTransparency.catrobat> <out.catrobat>"""
import io, math, re, struct, sys, wave, zipfile
src, out = sys.argv[1], sys.argv[2]
x = zipfile.ZipFile(src).read("code.xml").decode()
# Its "test loop delay" assertion compares the loop's game time with the wall-clock timer, which a frame stalled on a
# loaded machine skews (the next frame's delta reaches back before the timer reset): commented out, without moving
# the brick[n] indexes that XStream references use, so the fixture only fails on what it adds.
loop = x.rindex('<brick type="AssertEqualsBrick">', 0, x.index("<value>loopRuntime</value>"))
x = x[:loop] + x[loop:].replace("<commentedOut>false</commentedOut>", "<commentedOut>true</commentedOut>", 1)
scene = re.search(r"<scene>\s*<name>([^<]*)</name>", x)[1]
def tone(seconds, hertz):  # 8 kHz mono 16-bit
    buf = io.BytesIO()
    with wave.open(buf, "wb") as w:
        w.setnchannels(1); w.setsampwidth(2); w.setframerate(8000)
        w.writeframes(b"".join(struct.pack("<h", int(8000 * math.sin(2 * math.pi * hertz * i / 8000))) for i in range(int(8000 * seconds))))
    return buf.getvalue()
SOUNDS = {"tone": tone(2, 440), "blip": tone(0.2, 880)}
# The sound list of the object whose first script gets the new bricks.
sounds = x.rindex("<soundList/>", 0, x.index("<brickList>"))
x = x[:sounds] + "<soundList>" + "".join(f'\n            <sound fileName="{name}.wav" name="{name}">\n              <midiFile>false</midiFile>\n            </sound>' for name in SOUNDS) + "\n          </soundList>" + x[sounds + len("<soundList/>"):]
def play_and_wait(sound, compared, ids):  # and assert how the time it took compares with 1.8 s
    return f"""<brick type="ResetTimerBrick">
                  <brickId>00000000-0000-4000-8000-00000000000{ids[0]}</brickId>
                  <commentedOut>false</commentedOut>
                </brick>
                <brick type="PlaySoundAndWaitBrick">
                  <brickId>00000000-0000-4000-8000-00000000000{ids[1]}</brickId>
                  <commentedOut>false</commentedOut>
                  <sound reference="../../../../../soundList/{sound}"/>
                </brick>
                <brick type="AssertEqualsBrick">
                  <brickId>00000000-0000-4000-8000-00000000000{ids[2]}</brickId>
                  <commentedOut>false</commentedOut>
                  <formulaList>
                    <formula category="ASSERT_EQUALS_EXPECTED">
                      <additionalChildren/>
                      <type>FUNCTION</type>
                      <value>TRUE</value>
                    </formula>
                    <formula category="ASSERT_EQUALS_ACTUAL">
                      <additionalChildren/>
                      <leftChild>
                        <additionalChildren/>
                        <type>SENSOR</type>
                        <value>TIMER</value>
                      </leftChild>
                      <rightChild>
                        <additionalChildren/>
                        <type>NUMBER</type>
                        <value>1.8</value>
                      </rightChild>
                      <type>OPERATOR</type>
                      <value>{compared}</value>
                    </formula>
                  </formulaList>
                </brick>
                """
# The clone plays the short sound while the sprite waits longer than the long one would take.
bricks = play_and_wait("sound", "GREATER_THAN", "123") + """<brick type="CloneBrick">
                  <brickId>00000000-0000-4000-8000-000000000004</brickId>
                  <commentedOut>false</commentedOut>
                </brick>
                <brick type="WaitBrick">
                  <brickId>00000000-0000-4000-8000-000000000005</brickId>
                  <commentedOut>false</commentedOut>
                  <formulaList>
                    <formula category="TIME_TO_WAIT_IN_SECONDS">
                      <additionalChildren/>
                      <type>NUMBER</type>
                      <value>3</value>
                    </formula>
                  </formulaList>
                </brick>
                """
clone = f"""  <script type="WhenClonedScript" posX="0.0" posY="0.0">
              <brickList>
                {play_and_wait("sound[2]", "SMALLER_THAN", "678").rstrip()}
              </brickList>
              <commentedOut>false</commentedOut>
              <scriptId>00000000-0000-4000-8000-000000000009</scriptId>
            </script>
          """
# Before the first script's closing FinishStageBrick: inserting earlier would shift the brick[n] indexes that the
# project's XStream references use.
end = x.index("</brickList>")
finish = x.rindex('<brick type="FinishStageBrick">', 0, end)
x = x[:finish] + bricks + x[finish:]
last = x.index("</scriptList>", end)
x = x[:last] + clone + x[last:]
with zipfile.ZipFile(src) as base, zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for name in base.namelist():  # the base project's looks
        if "/images/" in name and not name.endswith(".nomedia"):
            z.writestr(name, base.read(name))
    z.writestr("code.xml", x)
    for name, wav in SOUNDS.items():
        z.writestr(f"{scene}/sounds/{name}.wav", wav)
