#!/usr/bin/env python3
"""Makes Moka's recorded voice: one mp3 per sentence he says.

Sentences: the fixed lines in config/moka_voice.php and every Ask & Answer
sentence (questions and answers, all levels) in
database/seeders/data/ask_answer/*.json. Each goes to
document/moka/<hash>.mp3 (git-ignored), hash = first 20 hex characters of
the SHA-1 of the sentence with its spaces squeezed — the same name
window.eosVoice.teddy looks for. Files already there are skipped, so it can
be run again after new missions. Upload: scripts/upload-media.py moka.

Needs the edge-tts package (pip install edge-tts) and network access to
Microsoft's speech service (no key).

Usage:
  python3 scripts/moka-voice.py [--dry] [--jobs 8]
"""
import asyncio
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "document" / "moka"


def squeeze(text: str) -> str:
    return re.sub(r"\s+", " ", text).strip()


def file_name(text: str) -> str:
    return hashlib.sha1(squeeze(text).encode("utf-8")).hexdigest()[:20] + ".mp3"


def config() -> dict:
    out = subprocess.run(
        ["php", "-r", "echo json_encode(require 'config/moka_voice.php');"],
        cwd=ROOT, capture_output=True, text=True, check=True,
    )
    return json.loads(out.stdout)


def sentences(lines: dict) -> list[str]:
    found = {squeeze(text) for text in lines.values()}
    for path in sorted((ROOT / "database/seeders/data/ask_answer").glob("*.json")):
        data = json.loads(path.read_text())
        items = data["items"] if isinstance(data, dict) else data
        for item in items:
            if not isinstance(item, dict):
                continue
            for side in ("q", "a"):
                for level in item.get(side, []):
                    found.add(squeeze(level[2]))
    return sorted(t for t in found if t)


async def make(text: str, voice: str, gate: asyncio.Semaphore) -> bool:
    import edge_tts

    target = OUT / file_name(text)
    async with gate:
        for attempt in range(3):
            try:
                await edge_tts.Communicate(text, voice).save(str(target))
                return True
            except Exception as error:  # network hiccup: try again
                if attempt == 2:
                    print(f"failed: {text!r}: {error}", file=sys.stderr)
                await asyncio.sleep(2)
    return False


async def main() -> None:
    settings = config()
    todo = [t for t in sentences(settings["lines"]) if not (OUT / file_name(t)).exists()]
    print(f"{len(todo)} sentences to make")
    if "--dry" in sys.argv or not todo:
        return
    OUT.mkdir(parents=True, exist_ok=True)
    jobs = int(sys.argv[sys.argv.index("--jobs") + 1]) if "--jobs" in sys.argv else 8
    gate = asyncio.Semaphore(jobs)
    done = 0
    for result in asyncio.as_completed([make(t, settings["voice"], gate) for t in todo]):
        done += await result
        if done % 200 == 0:
            print(f"{done} made")
    print(f"{done} of {len(todo)} made")


asyncio.run(main())
