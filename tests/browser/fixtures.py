"""Books for tests/browser/keyboard.sh: a text book whose second section is short, and a comic."""

import importlib.util
import sys
from pathlib import Path

sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location("epubs", Path(__file__).resolve().parent.parent / "fixtures" / "generate-epubs.py")
epubs = importlib.util.module_from_spec(spec)
spec.loader.exec_module(epubs)

output = Path(sys.argv[1])
output.mkdir(parents=True, exist_ok=True)

units = tuple(f"{number:02d}" for number in range(1, 11))
entries = epubs.book_entries("Synthetischer Gutenberg-Testtitel", units=units)
# The reader check scrolls: a long first and third section around a short second one.
words = {"01": 60, "03": 60}
for unit in units:
    text = "Ein erfundenes Beispiel. " * words.get(unit, 150)
    title = f"Beispielabschnitt {unit}"
    body = "<p>Kurz.</p>" if unit == "02" else f"<h1>{title}</h1><p>{text}</p>"
    entries[f"Book/seiten/abschnitt-{unit}.xhtml"] = epubs.xhtml(title, body)
epubs.write_epub(output / "text.epub", entries)

epubs.write_cbz(output / "comic.cbz", {f"page-{n}.png": epubs.synthetic_image(n) for n in range(1, 7)})
