#!/usr/bin/env bash
# Opens the built player in headless Chrome: checks that the demo pen drew its circle, and that the project loader reads
# Catroid's own test projects like the app does. Catches what compiling cannot: a Catroid bump whose web build compiles
# but no longer runs.
set -euo pipefail
cd "$(dirname "$0")/.."
CHROME=${CHROME:-$(command -v google-chrome || command -v chromium || echo "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome")}
SHOT=build/web/smoke.png

CHECK=build/web/loader-check
rm -rf build/web/smoke.port $CHECK
python3 scripts/check_loader.py prepare $CHECK build/catroid/catroid/src/androidTest/assets/catrobatTests fixtures

serve() { # <wait seconds> [fixtures dir]: starts smoke_server, sets PORT
  rm -f build/web/smoke.port
  python3 scripts/smoke_server.py build/dist/js/webapp build/web/smoke.port "$@" &
  SERVER=$!
  for _ in $(seq 50); do [ -s build/web/smoke.port ] && break; kill -0 $SERVER; sleep 0.2; done
  PORT=$(cat build/web/smoke.port)
}
trap 'kill $SERVER' EXIT

# WebGL runs on SwiftShader without a GPU; smoke_server holds the load event back so the stage gets 15 s to run.
# Chrome's log keeps the page's console, which says why when nothing was drawn: often an uncaught Java exception (logged
# by smoke_server) "Not available on the web: <method>" from a method build.sh stubbed (stub-report.tsv).
serve 15
"$CHROME" --headless=new --disable-gpu-sandbox --use-angle=swiftshader --enable-unsafe-swiftshader --enable-logging=stderr \
  --window-size=480,800 --hide-scrollbars --timeout=60000 --screenshot="$PWD/$SHOT" "http://127.0.0.1:$PORT/" \
  > /dev/null 2> build/web/smoke-chrome.log
PIXELS=$(python3 scripts/pen_pixels.py "$SHOT")
echo "Pen pixels on the stage: $PIXELS"
if [ "$PIXELS" -le 300 ]; then
  # Chrome logs every console message at INFO, errors and exceptions too, as [<prefix>:CONSOLE:<line>] "<message>",
  # source: <url> (<line>); a message of several lines continues without a prefix.
  echo "The page's console:"
  awk '/^\[[0-9][^ ]*\] / {show = /^\[[^ ]*:CONSOLE[:(]/; $0 = substr($0, index($0, "] ") + 2)}
    show && ++n <= 100
    /", source: [^ ]* \([0-9]+\)$/ {show = 0}
    END {if (n > 100) print "(" n - 100 " more lines in build/web/smoke-chrome.log)"; else if (!n) print "(empty)"}' \
    build/web/smoke-chrome.log
  exit 1
fi
kill $SERVER

# Catroid test projects with looks, played on the stage: each reports its result like on Android (7777 = success).
# testColorAtXY reads the stage's pixels, so it fails if looks are not drawn; sound-play-and-wait asserts that
# "play sound and wait" waits for the sound's length, also in a clone; speak-and-wait, that "speak and wait" ends;
# plot-and-open-url, that a plotted line is on the stage and that saving the plot and opening a link are offered;
# touching-color-maximize, that "touching color" and "color at x y" see the stage in a project that is not stretched;
# round-not-a-number, that rounding 0 / 0 gives 0 and doesn't end the project.
STAGE=build/web/stage-tests
rm -rf $STAGE
# testSetTransparency itself runs only in conformance.sh, which retries: its "test loop delay" assertion fails when a
# loaded machine stalls a frame. The fixtures made from it play its looks checks without that one.
for test in colorAtXY/testColorAtXY touchesColor/testColorTouchesColor; do
  mkdir -p "$STAGE/project-files/$(basename $test)/assets"
  unzip -q "build/catroid/catroid/src/androidTest/assets/catrobatTests/$test.catrobat" -d "$STAGE/project-files/$(basename $test)/assets"
done
mkdir -p $STAGE/project-files/sound-play-and-wait/assets  # fixtures/README.md
unzip -q fixtures/sound-play-and-wait.catrobat -d $STAGE/project-files/sound-play-and-wait/assets
mkdir -p $STAGE/project-files/speak-and-wait/assets
unzip -q fixtures/speak-and-wait.catrobat -d $STAGE/project-files/speak-and-wait/assets
mkdir -p $STAGE/project-files/plot-and-open-url/assets
unzip -q fixtures/plot-and-open-url.catrobat -d $STAGE/project-files/plot-and-open-url/assets
mkdir -p $STAGE/project-files/touching-color-maximize/assets
unzip -q fixtures/touching-color-maximize.catrobat -d $STAGE/project-files/touching-color-maximize/assets
mkdir -p $STAGE/project-files/round-not-a-number/assets
unzip -q fixtures/round-not-a-number.catrobat -d $STAGE/project-files/round-not-a-number/assets
for test in $(ls $STAGE/project-files); do
  serve 90 $STAGE  # released as soon as the test reports its result
  PAGE=$("$CHROME" --headless=new --disable-gpu-sandbox --use-angle=swiftshader --enable-unsafe-swiftshader \
    --window-size=480,800 --timeout=120000 --autoplay-policy=no-user-gesture-required \
    --dump-dom "http://127.0.0.1:$PORT/?autostart#$test" 2> /dev/null | tr '\n' ' ')
  kill $SERVER
  RESULT=$(grep -o 'data-test-result="[^"]*"' <<< "$PAGE" || true)
  echo "$test: ${RESULT:-no result}"
  [[ "$RESULT" == 'data-test-result="7777 '* ]]
  if [ "$test" = sound-play-and-wait ]; then  # the waits alone only prove the durations; this, that both played
    grep -q 'data-sounds-started="2"' <<< "$PAGE"
  fi
  if [ "$test" = plot-and-open-url ]; then  # without a click, both wait in a prompt over the stage
    grep -q 'download="plot.svg"' <<< "$PAGE"
    grep -q 'href="https://example.org/?q=%3Cb%3E"' <<< "$PAGE"
  fi
done

# Sensors: Chrome emulates a phone's orientation, motion, location and microphone, and Catroid's formulas must read
# them (fixtures/README.md).
SENSORS=build/web/sensors-test
rm -rf $SENSORS && mkdir -p $SENSORS/project-files/sensors/assets
unzip -q fixtures/sensors.catrobat -d $SENSORS/project-files/sensors/assets
serve 0 $SENSORS
python3 scripts/sensors_check.py "$CHROME" "http://127.0.0.1:$PORT/?autostart#sensors"
kill $SERVER

# Restart: through the start screen, the button over the stage must reset the project's counter to its initial value
# and let it count again (fixtures/README.md).
RESTART=build/web/restart-test
rm -rf $RESTART && mkdir -p $RESTART/project-files/restart/assets
unzip -q fixtures/restart.catrobat -d $RESTART/project-files/restart/assets
serve 0 $RESTART
python3 scripts/restart_check.py "$CHROME" "http://127.0.0.1:$PORT/#restart"
kill $SERVER

# Ask: the question must show, pause the stage and pass the typed answer on (fixtures/README.md).
ASK=build/web/ask-test
rm -rf $ASK && mkdir -p $ASK/project-files/ask/assets
unzip -q fixtures/ask.catrobat -d $ASK/project-files/ask/assets
serve 0 $ASK
python3 scripts/ask_check.py "$CHROME" "http://127.0.0.1:$PORT/?autostart#ask"
kill $SERVER

# Bricks: one that the browser cannot run may stop its own script, not the stage.
BRICKS=build/web/bricks-test
rm -rf $BRICKS && mkdir -p $BRICKS/project-files/bricks/assets
CODE=$BRICKS/project-files/bricks/assets/code.xml
python3 scripts/bricks_check.py project build/catroid/catroid/src/main/java/org/catrobat/catroid/content/bricks $CODE
serve 0 $BRICKS
python3 scripts/bricks_check.py play "$CHROME" "http://127.0.0.1:$PORT/?autostart#bricks" $CODE
kill $SERVER

# The loader check runs synchronously once the page has loaded; --virtual-time-budget keeps headless Chrome from
# dumping the page before it has finished. timeout: a hung renderer must not hold the job until its time limit (macOS
# has no timeout unless coreutils provides gtimeout).
serve 0 $CHECK
LIMIT=$(command -v timeout || command -v gtimeout || true)
${LIMIT:+$LIMIT 900} "$CHROME" --headless=new --virtual-time-budget=600000 --timeout=660000 \
  --dump-dom "http://127.0.0.1:$PORT/#check" > $CHECK/page.html 2> $CHECK/chrome.log
python3 scripts/check_loader.py compare $CHECK $CHECK/page.html
