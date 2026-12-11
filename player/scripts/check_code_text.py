"""Checks that the code view's text mode (export.mjs --text, web/code-export/text.mjs) puts in Catroid's English as
share's CodeViewLocalizer does: every text with a string marker that check_code_export.py --texts saved from Catroid's
catrobatTests and the fixtures, resolved by both. Needs PHP with intl and Catroweb's Composer dependencies.

  check_code_text.py <built code-export dir> <texts.json>

Prints each text the two resolve differently, then a summary."""
import json
import subprocess
import sys
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]

# text.mjs's localize, with the export's own English
TEXT_MODE = """
import { readFileSync } from 'node:fs'
import { pathToFileURL } from 'node:url'
const [dir, texts] = process.argv.slice(1)
const { localize } = await import(pathToFileURL(`${dir}/text.mjs`).href)
const english = JSON.parse(readFileSync(`${dir}/strings/en.json`, 'utf8'))
process.stdout.write(JSON.stringify(JSON.parse(readFileSync(texts, 'utf8')).map((text) => localize(text, english))))
"""

# share's CodeViewLocalizer, for a viewer whose language is English
SHARE = r"""
require 'vendor/autoload.php';
$localizer = new App\Project\CodeView\CodeViewLocalizer(new App\Project\CodeView\CodeExportRunner($argv[1], new Psr\Log\NullLogger()));
$texts = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
echo json_encode(array_map(static fn (string $text): string => $localizer->localize($text, 'en'), $texts), JSON_THROW_ON_ERROR);
"""


def resolved(command):
    result = subprocess.run(command, capture_output=True, text=True, cwd=ROOT, timeout=600)
    if result.returncode:
        sys.exit(f"{command[0]} failed: {result.stderr.strip()[-500:]}")
    return json.loads(result.stdout)


def main(export_dir, texts_file):
    export_dir, texts_file = str(Path(export_dir).resolve()), str(Path(texts_file).resolve())
    texts = json.loads(Path(texts_file).read_text())
    if not texts:
        print("no texts with string markers: did check_code_export.py --texts run first?")
        return 1
    text_mode = resolved(["node", "--input-type=module", "-e", TEXT_MODE, export_dir, texts_file])
    share = resolved(["php", "-r", SHARE, export_dir, texts_file])
    assert len(text_mode) == len(share) == len(texts), (len(text_mode), len(share), len(texts))
    differ = [(text, a, b) for text, a, b in zip(texts, text_mode, share) if a != b]
    for text, a, b in differ:
        print(f"{text!r}: text mode {a!r}, share {b!r}")
    print(f"{len(texts)} texts with string markers, {len(differ)} resolved differently")
    return 1 if differ else 0


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:]))
