# Loader fixtures

Projects for `scripts/check_loader.py` that Catroid's own `catrobatTests` do not cover. `smoke.sh` checks them together.

The four made from Catroid's `testSetTransparency.catrobat` have its "test loop delay" assertion commented out: it
compares the loop's game time with the wall-clock timer, which a frame stalled on a loaded machine skews, so they only
fail on what they add.

- `lego-nxt-settings.catrobat`: Catroid's `catrobatTests/motion/testMoveStepsBrick.catrobat` with a Lego NXT setting
  (four sensor ports) added to the header, the shape Mindstorms projects have.
- `sound-play-and-wait.catrobat`: Catroid's `catrobatTests/bricks/looks/testSetTransparency.catrobat` with a two-second
  tone and one of 0.2 s (`Scene (1)/sounds/`) and, before its first script's finish brick, reset timer, play sound and
  wait, and an assertion that the timer is past 1.8 s. Then a clone does the same with the short sound and asserts that
  the timer is below 1.8 s, so it fails when the clone plays the first sound instead. Made by
  `scripts/make_sound_fixture.py`; `smoke.sh` plays it on the stage.
- `speak-and-wait.catrobat`: plain `testSetTransparency.catrobat` with reset timer, "speak Hello and wait" and an
  assertion that the timer is past 0.3 s before that finish brick: it passes only if "speak and wait" waits (for the
  speech, or its time-out where the browser never reports the end). Made by `scripts/make_speak_fixture.py`;
  `smoke.sh` plays it on the stage.
- `plot-and-open-url.catrobat`: plain `testSetTransparency.catrobat` with, before that finish brick, a line plotted
  from (-300, -600) to (300, -600), "save plot" as `plot` and "open URL" `example.org/?q=<b>`. Made by `scripts/make_plot_fixture.py`; `smoke.sh` plays it on the stage and checks that,
  without a click, the player offers `plot.svg` and `https://example.org/?q=%3Cb%3E` in its prompts.
- `sensors.catrobat`: plain `testSetTransparency.catrobat` with, before that finish brick, "vibrate for 0.3 seconds",
  "wait until" the readings are in, an assertion that inclination x and y, compass direction, acceleration x, y and z,
  latitude, longitude, day and hour, rounded and joined by spaces, are `30 20 90 1 2 3 47 15 2 1`, and one that the loudness is above 0.
  Made by `scripts/make_sensors_fixture.py`; `smoke.sh` plays it with `scripts/sensors_check.py`, which has headless
  Chrome emulate a phone with that orientation (alpha 90, beta 20, gamma -30), linear acceleration (1, 2, 3), location
  (47.07, 15.44), time (1:30 on January 2 in India) and its fake microphone, and checks that the page vibrated.
- `restart.catrobat`: a variable `counter` that counts up from 0 every 0.3 s and a pen line from x = -200 to
  -200 + 10 \* counter along y = 0. Made by `scripts/make_restart_fixture.py`; `smoke.sh` plays it with
  `scripts/restart_check.py`, which clicks through the start screen, reads the counter off the line, clicks the restart
  button once it is at 10 or more, and checks that it starts again from 0 and counts again.
- `ask.catrobat`: asks "What's your name?" and, for a spoken answer, "And your color?", and asserts that the answers are
  `Ann B` and `Blue` and that a second script, which sets a variable after "speak Hello and wait", has not done so. Made
  by `scripts/make_ask_fixture.py`; `smoke.sh` plays it with `scripts/ask_check.py`, which leaves the first question open
  for three seconds, types the answer, presses Esc, which must not close it, and then answers the second.
- `touching-color-maximize.catrobat`: Catroid's `catrobatTests/touchesColor/testTouchesColorRotate.catrobat` with
  screen mode `MAXIMIZE` (as converted Scratch projects have it), a white background with a `#7f6927` floor at the
  bottom and a dark square as the sprite, both PNGs without Catroid's collision metadata. The sprite, at 80 %, falls
  until it touches the floor's colour (or has fallen past it), then asserts that it touches it and that "color at x
  y" in the floor equals `#7f6927` within 2 % (GPUs may round it by one). Made by
  `scripts/make_touching_color_fixture.py`; `smoke.sh` plays it on the stage.
- `round-not-a-number.catrobat`: Catroid's `catrobatTests/formula/testRoundFunction.catrobat` with one more assertion
  before its finish brick: "round(0 / 0)", which is NaN in there, equals 0. Made by `scripts/make_round_fixture.py`;
  `smoke.sh` plays it on the stage.
- `share/`: 23 of share's most downloaded projects, made with Catrobat language 0.9 to 0.999 and named
  `<language version>-<start of the project id>`, each with only its `code.xml` and the header fields naming the
  author or device emptied. They cover how `ProjectLoader` reads old projects: without scenes, with the XML upgrade
  before 0.93 (`modifyXMLToSupportUnknownFields`) and into the legacy classes before 0.9991.
- `scratch/`: `music`, written by hand (set instrument, play note, play drum), and five shared Scratch projects, as `project.json` plus their costumes and sounds, for
  `scripts/scratch_check.sh`: Car driving (pen, custom blocks, lists, clones), Space Ping Pong, a 3D cube drawn with
  maths, Tower Defense (clones) and Xadrez (chess). Each folder's `credit.json` names the title, author and link;
  shared Scratch projects are CC BY-SA 2.0. The five are fetched with `scripts/fetch_scratch_fixture.py`.
