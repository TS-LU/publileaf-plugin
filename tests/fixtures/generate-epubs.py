"""Generate deterministic, fictional EPUB, CBZ and PDF fixtures without dependencies."""

import argparse
import hashlib
import io
import re
import struct
import zlib
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZIP_STORED, ZipFile, ZipInfo

CONTAINER = """<?xml version="1.0" encoding="UTF-8"?>
<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
  <rootfiles><rootfile full-path="Book/package.opf" media-type="application/oebps-package+xml"/></rootfiles>
</container>"""
UNITS = ("03", "01", "06", "02", "04", "05")


def png_chunk(kind, data):
    return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data))


def synthetic_image(index, width=48, height=72):
    rows = bytearray()
    for y in range(height):
        rows.append(0)
        for x in range(width):
            rows.extend((45 + index * 19, 84 + 50 * ((x // 8 + y // 12) % 2), 128))
    header = struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0)
    return b"\x89PNG\r\n\x1a\n" + png_chunk(b"IHDR", header) + png_chunk(b"IDAT", zlib.compress(rows)) + png_chunk(b"IEND", b"")


def xhtml(title, body, head=""):
    return f"""<?xml version="1.0" encoding="UTF-8"?>
<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="de" lang="de">
<head><title>{title}</title>{head}</head><body>{body}</body></html>"""


def book_entries(title, *, fixed=False, cover=True, language="de", units=UNITS,
                 author="Example Author", words="Ein erfundenes Beispiel."):
    links = []
    items = ['<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>']
    spine = []
    entries = {"META-INF/container.xml": CONTAINER}
    if cover:
        items.append('<item id="cover" href="bilder/cover.png" media-type="image/png" properties="cover-image"/>')
        entries["Book/bilder/cover.png"] = synthetic_image(0)

    for unit in units:
        path = f"seiten/abschnitt-{unit}.xhtml"
        links.append(f'<li><a href="{path}">Abschnitt {unit}</a></li>')
        items.append(f'<item id="unit-{unit}" href="{path}" media-type="application/xhtml+xml"/>')
        spine.append(f'<itemref idref="unit-{unit}"/>')
        text = f"Beispielabschnitt {unit}"
        if fixed:
            name = f"panel-{unit}.png"
            items.append(f'<item id="panel-{unit}" href="bilder/{name}" media-type="image/png"/>')
            entries[f"Book/bilder/{name}"] = synthetic_image(int(unit))
            body = f'<img src="../bilder/{name}" alt="Geometrische Testseite {unit}"/>'
            viewport = ('<meta name="viewport" content="width=480, height=720"/>'
                        '<style>body, html, img { padding: 0; margin: 0; display: block; width: 100%; height: 100% }</style>')
            entries[f"Book/{path}"] = xhtml(text, body, viewport)
        else:
            body = f"<h1>{text}</h1><p>SAMPLE_SECTION_{unit} – {words}</p>"
            if unit == UNITS[0]:
                body += '<p><img src="../bilder/figur.png" alt="Erfundene Abbildung"/></p>'
                items.append('<item id="figure" href="bilder/figur.png" media-type="image/png"/>')
                entries["Book/bilder/figur.png"] = synthetic_image(3, 240, 160)
            entries[f"Book/{path}"] = xhtml(text, body)

    entries["Book/nav.xhtml"] = xhtml("Inhalt", '<nav epub:type="toc" id="toc"><h1>Inhalt</h1><ol>' + "".join(links) + "</ol></nav>")
    layout = "pre-paginated" if fixed else "reflowable"
    creator = f"<dc:creator>{author}</dc:creator>" if author else ""
    entries["Book/package.opf"] = f"""<?xml version="1.0" encoding="UTF-8"?>
<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="pub-id">
<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
<dc:identifier id="pub-id">urn:publileaf-fixture:{layout}:{language}</dc:identifier>
<dc:title>{title}</dc:title><dc:language>{language}</dc:language>{creator}
<meta property="dcterms:modified">2026-01-01T00:00:00Z</meta><meta property="rendition:layout">{layout}</meta>
</metadata>
<manifest>{"".join(items)}</manifest><spine>{"".join(spine)}</spine>
</package>"""
    return entries


def add_resources(entries, resources):
    """Declare extra files in the manifest: (id, href, media type, content)."""
    items = ""
    for ident, href, media_type, content in resources:
        items += f'<item id="{ident}" href="{href}" media-type="{media_type}"/>'
        entries[f"Book/{href}"] = content
    entries["Book/package.opf"] = entries["Book/package.opf"].replace("</manifest>", items + "</manifest>")


def styled_page(unit, body, head="", doctype="<!DOCTYPE html>\n"):
    page = xhtml(f"Beispielabschnitt {unit}", body, head)
    return page.replace("?>\n<html", f"?>\n{doctype}<html", 1)


def older_book(title="Fixture EPUB 2"):
    """The same fictional book in the older format: contents list, cover and page type of EPUB 2."""
    entries = exporter_book("word")
    package = entries["Book/package.opf"].replace('version="3.0"', 'version="2.0"').replace("<spine>", '<spine toc="ncx">')
    package = package.replace("Fixture word", title)
    package = package.replace('<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>', "")
    package = package.replace(' properties="cover-image"', "")
    package = re.sub(r"<meta property=.*?</meta>", "", package)
    package = package.replace("</metadata>", '<meta name="cover" content="cover"/></metadata>')
    entries["Book/package.opf"] = package.replace(
        "</package>", '<guide><reference type="text" title="Start" href="seiten/abschnitt-03.xhtml"/></guide></package>')
    del entries["Book/nav.xhtml"]
    doctype = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">'
    points = ""
    for index, unit in enumerate(UNITS, 1):
        page = f"Book/seiten/abschnitt-{unit}.xhtml"
        entries[page] = entries[page].replace("<!DOCTYPE html>", doctype)
        points += (f'<navPoint id="p{index}" playOrder="{index}"><navLabel><text>Verzeichnis {unit}</text></navLabel>'
                   f'<content src="seiten/abschnitt-{unit}.xhtml#t{unit}"/></navPoint>')
    ncx = ('<?xml version="1.0" encoding="UTF-8"?>\n<!DOCTYPE ncx PUBLIC "-//NISO//DTD ncx 2005-1//EN" "http://www.daisy.org/z3986/2005/ncx-2005-1.dtd">\n'
           '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1"><head/><docTitle><text>x</text></docTitle><navMap>'
           + points + "</navMap></ncx>")
    add_resources(entries, [("ncx", "toc.ncx", "application/x-dtbncx+xml", ncx)])
    return entries


def write_older_fixtures(output):
    """EPUB 2: one usual book, and the ways in which the older format must not open a gap."""
    package, ncx, page = "Book/package.opf", "Book/toc.ncx", "Book/seiten/abschnitt-01.xhtml"
    write_epub(output / "older-epub2.epub", older_book())
    # Large contents lists: one, and several of the same size. Reading them must not add up.
    large = ('<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><head>' + '<meta a="" b=""/>' * 230000 + "</head><navMap/></ncx>")
    for name, count in (("one", 1), ("several", 4)):
        entries = older_book()
        add_resources(entries, [(f"large-{i}", f"large-{i}.ncx", "application/x-dtbncx+xml", large) for i in range(count)])
        write_epub(output / f"older-large-{name}.epub", entries)
    # A package with very many entries, cover names and used ids: marking a copy must not compare them all.
    entries = older_book()
    add_resources(entries, [(f"style-{i}", f"style-{i}.css", "text/css", "p{}") for i in range(3000)])
    names = "".join(f'<meta name="cover" content="none-{i}"/>' for i in range(30000))
    used = "".join(f'<x xmlns="" id="publileaf-owner{"-1" * i}"/>' for i in range(300))
    entries[package] = entries[package].replace('<meta name="cover"', names + '<meta name="cover"').replace("</metadata>", used + "</metadata>")
    write_epub(output / "older-many-names.epub", entries)
    # Entries at places where a package has none are not read, and so must not reach a sold copy.
    nested = '<x xmlns=""><item xmlns="http://www.idpf.org/2007/opf" id="far" href="https://example.invalid/far.css" media-type="text/css" properties="cover-image"/></x></manifest>'
    for name, entries in (("older", older_book()), ("usual", exporter_book("word"))):
        entries[package] = entries[package].replace("</manifest>", nested)
        write_epub(output / f"nested-item-{name}.epub", entries)
    first = 'src="seiten/abschnitt-03.xhtml#t03"'
    changes = {
        "older-script": (page, "</head>", "<script>x</script></head>"),
        "older-remote-style": (page, "</head>", '<style>p { background: url(https://example.invalid/a.png) }</style></head>'),
        "older-ncx-script": (ncx, first, 'src="javascript:alert(1)"'),
        "older-ncx-web": (ncx, first, 'src="https://example.invalid/"'),
        "older-ncx-missing": (ncx, first, 'src="seiten/fehlt.xhtml"'),
        "older-ncx-sound": (ncx, "<navLabel>", '<navLabel><audio src="https://example.invalid/a.mp3"/>'),
        "older-ncx-base": (ncx, "<navMap>", '<navMap xml:base="https://example.invalid/">'),
        "older-ncx-handler": (ncx, "<navMap>", '<navMap onclick="x()">'),
        "older-ncx-style": (ncx, "<navMap>", '<navMap style="background: url(https://example.invalid/a.png)">'),
        "older-ncx-foreign": (ncx, "<navMap>", '<script xmlns="http://www.w3.org/1999/xhtml">x</script><navMap>'),
        "older-ncx-stylesheet": (ncx, "<ncx ", '<?xml-stylesheet href="https://example.invalid/a.css"?><ncx '),
        "older-guide-web": (package, 'title="Start" href="seiten/abschnitt-03.xhtml"', 'title="Start" href="https://example.invalid/"'),
        "older-ncx-root": (ncx, 'xmlns="http://www.daisy.org/z3986/2005/ncx/"', 'xmlns="https://example.invalid/"'),
        "older-no-contents": (package, '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>', ""),
        "older-fixed": (package, "</metadata>", '<meta property="rendition:layout">pre-paginated</meta></metadata>'),
        "older-html": (package, 'abschnitt-01.xhtml" media-type="application/xhtml+xml"', 'abschnitt-01.xhtml" media-type="text/html"'),
        "older-version": (package, 'version="2.0"', 'version="1.2"'),
    }
    for name, (entry, old, new) in changes.items():
        entries = older_book()
        assert old in entries[entry], name
        entries[entry] = entries[entry].replace(old, new, 1)
        write_epub(output / f"hostile-{name}.epub", entries)


def exporter_book(tool):
    """Fictional imitations of the markup common export tools produce; not real exports."""
    entries = book_entries(f"Fixture {tool}")
    css = ('@namespace epub "http://www.idpf.org/2007/ops";\n@namespace svg url("http://www.w3.org/2000/svg");\n'
           '/* Licence: https://example.invalid/licence */\n'
           '@media screen and (max-width:600px) { p { margin: 0; } }\n'
           '[epub|type~="z3998:fiction"] { font-style: normal; }\n'
           '.u::after { content: "https://example.invalid/credits"; } /* @import "https://example.invalid/x.css"; */\n'
           ':root { --gap: min(2em, 5vw); } h2:not(.x):nth-child(2n+1) { margin: var(--gap) 0 0 calc(1em + 2px); font-size: clamp(1em, 2vw, 3em); }\n'
           '.g { background: -webkit-linear-gradient(top, rgb(0 0 0), hsl(1 2% 3%)); transform: translate(1px, 2px) rotate(3deg); }\n'
           '@supports selector(a:is(.b)) { @page { @bottom-center { content: counter(page); } } } @list l0:level1 { mso-level-number-format: bullet; }\n'
           'v\\:* { behavior: url(#default#VML); } <!-- .w { color: red } -->\n'
           'q::before { content: "\\201C"; } .note::before { content: "Note: "; } .sep::after { content: "//"; }\n'
           '@font-face { font-family: Fixture; src: url(../fonts/fixture.otf); }\n'
           'li { list-style-image: url("data:image/gif;base64,R0lGODlhAQABAAAAACw="); }\n'
           "body { font-family: Fixture; } .italic { font-style: italic; } p { text-indent: 1em; }")
    link = '<link rel="stylesheet" type="text/css" href="../styles/book.css"/>'
    resources = [("css", "styles/book.css", "text/css", css)]
    heads = {
        "calibre": '<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>' + link,
        "word": '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8"/>'
                '<style type="text/css">p.MsoNormal { margin: 0; }</style>' + link,
        "vellum": link,
        "indesign": link + '<link rel="stylesheet" type="application/vnd.adobe-page-template+xml" href="../styles/page-template.xpgt"/>',
    }
    font_type = "application/vnd.ms-opentype" if tool == "indesign" else "font/otf"
    resources.append(("font", "fonts/fixture.otf", font_type, b"OTTO fictional font"))
    if tool == "indesign":
        resources.append(("xpgt", "styles/page-template.xpgt", "application/vnd.adobe-page-template+xml",
                          '<ade:template xmlns="http://www.w3.org/1999/xhtml" xmlns:ade="http://ns.adobe.com/2006/ade">'
                          '<!-- see "https://example.invalid/adobe" --></ade:template>'))
    resources.append(("illustration", "bilder/illustration.png", "image/png", synthetic_image(4, 240, 160)))
    resources.append(("ornament", "bilder/ornament.png", "image/png", synthetic_image(5, 24, 24)))
    add_resources(entries, resources)
    for unit in UNITS:
        body = (f'<div class="chapter" style="margin: 0"><h1 class="title" id="t{unit}">Beispielabschnitt {unit}</h1>'
                f'<p class="MsoNormal" style="color: #123">SAMPLE_SECTION_{unit} – <em>sehr</em> <span class="italic">erfunden</span> '
                f'und <strong style="x:y">deutlich</strong>. <a href="https://example.invalid/autor">Mehr</a></p>'
                '<ul><li>Eins</li><li>Zwei</li></ul><blockquote><p>Zitat &lt;script&gt;</p></blockquote>'
                '<figure><img src="../bilder/illustration.png" alt="Erfundene Zeichnung"/></figure>'
                '<p><img src="../bilder/ornament.png" alt="Schmuck"/></p>'
                '<p hidden="hidden">HIDDEN_TEXT</p><template><p>HIDDEN_TEXT</p></template>'
                '</div>')
        if tool == "vellum":
            # An inline drawing: neither its style rules nor its labels belong in a text sample.
            body += f'<svg {SVG} viewBox="0 0 10 10"><style>.late {{ fill: red }} /* STYLE_TEXT */</style><text>STYLE_TEXT</text></svg>'
            href = f'href="seiten/abschnitt-{unit}.xhtml"'
            entries["Book/package.opf"] = entries["Book/package.opf"].replace(href, href + ' properties="svg"')
        entries[f"Book/seiten/abschnitt-{unit}.xhtml"] = styled_page(unit, body, heads[tool])
    if tool == "calibre":
        # Calibre wraps the cover in an SVG page at the start of the reading order.
        cover = ('<div><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 48 72">'
                 '<image width="48" height="72" xlink:href="../bilder/cover.png"/></svg></div>')
        entries["Book/seiten/abschnitt-03.xhtml"] = styled_page("03", cover, link, "")
        entries["Book/package.opf"] = entries["Book/package.opf"].replace(
            'href="seiten/abschnitt-03.xhtml"', 'href="seiten/abschnitt-03.xhtml" properties="svg"')
    return entries


EXPORTERS = ("calibre", "word", "vellum", "indesign")
SVG = 'xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"'
# Active or remote content that stays rejected when styling is accepted.
HOSTILE_BODY = {
    "script": "<script>void 0</script>",
    "handler": '<p onclick="void 0">x</p>',
    "remote-image": '<img src="https://example.invalid/pixel.png" alt="x"/>',
    "script-link": '<a href="javascript:void(0)">x</a>',
    "data-link": '<a href="data:text/html,x">x</a>',
    "svg-script": f"<svg {SVG}><script>void 0</script></svg>",
    "svg-foreign": f"<svg {SVG}><foreignObject/></svg>",
    "svg-remote": f'<svg {SVG}><image xlink:href="https://example.invalid/a.png"/></svg>',
    "svg-paint": f'<svg {SVG}><rect fill="url(https://example.invalid/a.svg#p)"/></svg>',
    "css-attribute": '<p style="background: url(//example.invalid/a.png)">x</p>',
    "css-block": '<style>@import "https://example.invalid/a.css";</style>',
    "ping": '<a href="https://example.invalid/" ping="https://example.invalid/p">x</a>',
}
HOSTILE_HEAD = {
    "refresh": '<meta http-equiv="refresh" content="0;url=https://example.invalid/"/>',
    "remote-style": '<link rel="stylesheet" href="https://example.invalid/a.css"/>',
    "preload": '<link rel="preload" href="../bilder/cover.png"/>',
}


def write_exporter_fixtures(output):
    for tool in EXPORTERS:
        write_epub(output / f"export-{tool}.epub", exporter_book(tool))
    for name in (*HOSTILE_BODY, *HOSTILE_HEAD):
        entries = exporter_book("vellum")
        page = styled_page("03", HOSTILE_BODY.get(name, "") + "<p>x</p>", HOSTILE_HEAD.get(name, ""))
        entries["Book/seiten/abschnitt-03.xhtml"] = page
        write_epub(output / f"hostile-{name}.epub", entries)
    entity = exporter_book("vellum")
    entity["Book/seiten/abschnitt-03.xhtml"] = styled_page("03", "<p>x</p>", "", '<!DOCTYPE html [<!ENTITY a "b">]>\n')
    write_epub(output / "hostile-doctype.epub", entity)
    stylesheets = {
        # "#url(" is a hash and a block to a browser, so comments inside it still count.
        "css-hash-url-start": '#url(data:image/x,/*) " */ ) ; a { background: url(https://example.invalid/x) } /* " */',
        "css-hash-url": 'a { color: #url(data:image/x,/*) " */ ) ; background: url(https://example.invalid/x) ; /* " */ }',
        "css-hash-url-run": 'a { color: %#url(#/*) " */ ) ; background: url(https://example.invalid/x) ; /* " */ }',
        "css-triple-slash": 'p { background: image-set("///example.invalid/a.png" 1x) }',
        "css-webkit-set": 'p { background: -webkit-image-set("a.png" 1x) }',
        "css-escaped-function": 'p { background: \\69mage-set("a.png" 1x) }',
        "css-escaped-import": '@\\69mport "a.css";',
        "css-src": 'p { background: src("a.png") }',
        "css-image": 'p { background: image("a.png") }',
        "css-var-url": ':root { --a: "https://example.invalid/a.png" } p { background: url(var(--a)) }',
        "css-charset": '@charset "utf-7"; p { color: red }',
        "css-missing-target": "p { background: url(../images/absent.png) }",
        "css-data-document": 'p { background: url("data:text/html,x") }',
        "css-unknown-function": "p { width: expression(alert(1)) }",
        "css-unknown-rule": "@document url(a) { p { color: red } }",
        "css-open-comment": "p { color: red } /* open",
        "css-open-string": 'p::after { content: "open }\n p { color: red }',
        "css-backslash-newline": "p { color: red }\\\n",
        "css-file": "p { background: url('https://example.invalid/a.png') }",
        "css-escape": "p { background: u\\72l(\\68ttps://example.invalid/a.png) }",
        "css-comment": '@import/**/"https://example.invalid/a.css";',
        "css-image-set": 'p { background: image-set("a.png" 1x, "https://example.invalid/a.png" 2x) }',
        "css-encoding": "p { color: red }".encode("utf-16"),
        "css-set-after-data": 'p { background: image-set("data:image/png;base64,AAAA" 1x, "https://example.invalid/a.png" 2x) }',
        "css-set-scheme-only": 'p { background: image-set("https:example.invalid/a.png" 1x) }',
        "css-url-scheme-only": "p { background: url(https:example.invalid/a.png) }",
        "css-namespace-flood": "@namespace " * 18000 + ")x; p { background: url(https://example.invalid/a.png) }",
        "css-space-flood": "p { background: url(" + " " * 200000 + "https://example.invalid/a.png) }",
        "css-xmlns-cover": '/* xmlns=" */ p { background: url(https://example.invalid/a.png) } /* " */',
        "css-backslashes": 'p { background: url("\\\\\\\\example.invalid/a.png") }',
    }
    for name, css in stylesheets.items():
        entries = exporter_book("vellum")
        entries["Book/styles/book.css"] = css
        write_epub(output / f"hostile-{name}.epub", entries)
    templates = {
        "xpgt-attribute": '<ade:template xmlns:ade="http://ns.adobe.com/2006/ade"><ade:x src="&#104;ttps://example.invalid/a.css"/></ade:template>',
        "xpgt-text": '<ade:template xmlns:ade="http://ns.adobe.com/2006/ade"><![CDATA[//example.invalid/a.css]]></ade:template>',
        "xpgt-style": '<ade:template xmlns:ade="http://ns.adobe.com/2006/ade"><ade:x style="background:url(&#104;ttps://example.invalid/a.png)"/></ade:template>',
        "xpgt-instruction": '<?xml-stylesheet href="a.css"?><ade:template xmlns:ade="http://ns.adobe.com/2006/ade"/>',
        "xpgt-broken": '<ade:template>',
    }
    for name, template in templates.items():
        entries = exporter_book("indesign")
        entries["Book/styles/page-template.xpgt"] = template
        write_epub(output / f"hostile-{name}.epub", entries)
    for name, markup in {
        "style-block-set": '<style>p { background: image-set("///example.invalid/a.png" 1x) }</style>',
        "style-attribute-set": '<p style="background: image-set(\'///example.invalid/a.png\' 1x)">x</p>',
    }.items():
        entries = exporter_book("vellum")
        page = "Book/seiten/abschnitt-01.xhtml"
        anchor = "</head>" if markup.startswith("<style") else "</body>"
        assert anchor in entries[page]
        entries[page] = entries[page].replace(anchor, markup + anchor, 1)
        write_epub(output / f"hostile-{name}.epub", entries)
    # A declared encoding other than UTF-8 could hide a document type from checks on the bytes.
    for name, prolog in {
        "xml-utf7-doctype": '<?xml version="1.0" encoding="UTF-7"?>+ADw-!DOCTYPE html +AFs-+ADw-!ENTITY x +ACI-hidden+ACI-+AD4-+AF0-+AD4-',
        "xml-latin1": '<?xml version="1.0" encoding="ISO-8859-1"?>',
    }.items():
        entries = exporter_book("vellum")
        page = "Book/seiten/abschnitt-01.xhtml"
        source = entries[page]
        source = source[source.index("<html"):].replace("+", "")
        entries[page] = prolog + source.encode("ascii", "xmlcharrefreplace").decode()
        write_epub(output / f"hostile-{name}.epub", entries)
    # Cases where a browser reads a file differently from the check, and oversized styles.
    page = "Book/seiten/abschnitt-01.xhtml"
    css = "Book/styles/book.css"
    link = '<link rel="stylesheet" type="text/css" href="../styles/book.css"/>'
    xpgt = "application/vnd.adobe-page-template+xml"

    def variant(name, head=None, body=None, files=(), css_text=None, book="vellum"):
        entries = exporter_book(book)
        if head is not None:
            assert "</head>" in entries[page]
            entries[page] = entries[page].replace("</head>", head + "</head>", 1)
        if body is not None:
            entries[page] = entries[page].replace("</body>", body + "</body>", 1)
        if css_text is not None:
            entries[css] = css_text
        if files:
            add_resources(entries, list(files))
        write_epub(output / f"hostile-{name}.epub", entries)

    hidden = '@import "https://example.invalid/a.css";'
    # Markup that reads differently when a reader takes the page for HTML.
    for name, body in {
        "upper-case-name": "<SCRIPT>void 0</SCRIPT>",
        "short-comment": "<!--><p>x</p>-->",
        "dash-comment": "<!---><p>x</p>-->",
        "cdata-markup": "<![CDATA[><script>void 0</script>]]>",
        "instruction-markup": "<?note > <script>void 0</script>?>",
        "html-drawing-animate": "<svg><a><animate attributeName=\"href\" values=\"javascript:void(0)\"/><text>x</text></a></svg>",
        "html-drawing-set": "<svg><set attributeName=\"href\" to=\"javascript:void(0)\"/></svg>",
        "drawing-animate": f"<svg {SVG}><a xmlns=\"http://www.w3.org/1999/xhtml\"><animate attributeName=\"href\" values=\"x\"/></a></svg>",
        "drawing-desc-title": f"<svg {SVG}><desc><title/><!--</title><script>void 0</script>--></desc></svg>",
        "drawing-left-early": f"<svg {SVG}><p xmlns=\"http://www.w3.org/1999/xhtml\"/><title/><!--</title><script>void 0</script>--></svg>",
        "drawing-desc-style": f"<svg {SVG}><desc><style>&#47;&#42; {{}} body{{background:url(https://example.invalid/a)}} &#42;&#47;</style></desc></svg>",
        "drawing-left-style": f"<svg {SVG}><b xmlns=\"http://www.w3.org/1999/xhtml\"/><style>&#47;&#42; {{}} body{{background:url(https://example.invalid/a)}} &#42;&#47;</style></svg>",
        "template-title": "<template><col/><title/></template><?x ><script>void 0</script>?>",
        "template-refresh": "<template><col/><title/></template><p>x</p><meta HTTP-EQUIV=\"refresh\" content=\"0;url=https://example.invalid/\"/>",
        "title-in-body": "<title/>",
        "template-upper-title": "<template><col/><TITLE/></template><SCRIPT>void 0</SCRIPT>",
        "template-upper-textarea": "<template><col/><TEXTAREA/></template><SCRIPT>void 0</SCRIPT>",
        "template-drawing-title": "<template><col/><title xmlns=\"http://www.w3.org/2000/svg\"/></template><SCRIPT>void 0</SCRIPT>",
        "template-drawing-refresh": "<template><col/><title xmlns=\"http://www.w3.org/2000/svg\"/></template><meta HTTP-EQUIV=\"refresh\" content=\"0;url=https://example.invalid/\"/>",
        "cdata-drawing": "<p><![CDATA[ ><svg><p>]]></p><p><![CDATA[ ><script>void 0</script>]]></p>",
        "comment-drawing": "<style><!--</style><svg><desc><title/>--></style><!--</title><script>void 0</script>-->",
        "template-col-cdata": "<p><![CDATA[ ><template><col><title></template><script>void 0</script></title> ]]></p>",
        "template-col-comment": "<style><!--</style><template><col><title></template><script>void 0</script></title>--></style>",
        "frameset-markup": "<frameset><style><![CDATA[ ><frame src=\"javascript:void 0\"> ]]></style></frameset>",
        "select-markup": "<select><title/></select><title></title>",
        "html-drawing-paint": "<svg><rect fill=\"url(https://example.invalid/a.svg#p)\"/></svg>",
        "style-references": "<style>&#47;&#42; {} body{background:url(https://example.invalid/a)} &#42;&#47;</style>",
        "style-across-comment": "<style>a{b:\"<!-- /* \"} body{background:url(https://example.invalid/a)} x{y:\"*/ -->\"}</style>",
        "style-self-closed": "<style/><p>{} body{background:url(https://example.invalid/a)}</p>",
    }.items():
        variant(name, body=body)
    variant("comment-end-tag", head="<title/><!--</title><script>void 0</script>-->")
    variant("name-case-refresh", head="<meta HTTP-EQUIV=\"refresh\" content=\"0;url=https://example.invalid/\"/>")
    variant("meta-charset", head='<meta charset="Shift_JIS"/>')
    # Harmless comments, instructions and CDATA sections stay accepted.
    entries = exporter_book("vellum")
    assert "</head>" in entries[page] and "</body>" in entries[page]
    entries[page] = entries[page].replace("</head>", "<meta charset=\"UTF-8\"/><style>/*<![CDATA[*/ p { margin: 0 } /*]]>*/</style></head>", 1).replace(
        "</body>", "<!-- <p>earlier wording</p> a -> b --><pre><![CDATA[<p class=\"x\">List<String></p>]]></pre><!-- <title>Old</title> <style>p{}</style> --><!--[if lt IE 9]><script src=\"old.js\"></script><![endif]--><p data-AmznRemoved=\"1\">x</p><?pagebreak number=\"2\"?><p><![CDATA[1 < 2 > 0]]></p></body>", 1)
    write_epub(output / "benign-markup.epub", entries)
    variant("style-child", head=f"<style><b>/*</b>{hidden}<b>*/</b></style>")
    variant("style-comment", head=f"<style><!-- {hidden} --></style>")
    variant("svg-style-child", body=f'<svg xmlns="http://www.w3.org/2000/svg"><style><g>/*</g>{hidden}<g>*/</g></style></svg>')
    variant("css-control-escape", css_text='p { background: url("\\1//example.invalid/x") }',
            files=[("amp", "styles/&amp;", "image/png", synthetic_image(1))])
    entries = exporter_book("vellum")
    add_resources(entries, [("amp", "styles/&amp;", "image/png", synthetic_image(1))])
    entries["Book/styles/&"] = entries.pop("Book/styles/&amp;")
    entries[css] = 'p { background: url("\\1//example.invalid/x") }'
    write_epub(output / "hostile-css-control-escape.epub", entries)
    entries = exporter_book("vellum")
    assert link in entries[page]
    entries[page] = entries[page].replace(link, link.replace("<link ", '<link charset="GBK" '), 1)
    write_epub(output / "hostile-link-charset.epub", entries)
    template = f"<!-- {hidden} --><t/>"
    variant("template-as-css", files=[("t", "styles/t.css", xpgt, template)])
    variant("template-comment", files=[("t", "styles/t.xpgt", xpgt, template)])
    variant("page-as-image", files=[("e", "seiten/evil.xhtml", "image/png", "<html/>")])
    variant("link-to-image", body='<p><a href="../images/pixel.png">x</a></p>',
            files=[("px", "images/pixel.png", "image/png", synthetic_image(1))])
    variant("css-too-large", css_text="p { color: red }\n" * 70000)
    variant("template-too-large", files=[("t", "styles/t.xpgt", xpgt, "<t>" + "<a/>b" * 60000 + "</t>")])
    variant("charset-latin", css_text='@charset "windows-1252"; p { color: red }')
    entries = book_entries("Fixed instruction", fixed=True)
    first = next(name for name in sorted(entries) if name.endswith(".xhtml") and "<html" in entries[name] and "nav" not in name)
    entries[first] = entries[first].replace("<html", '<?xml-stylesheet href="https://example.invalid/a.css"?><html', 1)
    write_epub(output / "hostile-fixed-instruction.epub", entries)
    # A large but ordinary stylesheet and many repeated style attributes must still pass.
    entries = exporter_book("word")
    entries[css] += "\n.p { margin: 0 }" * 40000
    entries[page] = entries[page].replace("</body>", '<p style="margin: 0; color: #123">x</p>' * 20000 + "</body>", 1)
    write_epub(output / "export-large.epub", entries)
    # A case-insensitive disk would let the unchecked file replace the checked one.
    entries = exporter_book("vellum")
    entries["Book/styles/BOOK.css"] = '@import "https://example.invalid/a.css";'
    write_epub(output / "hostile-case-collision.epub", entries)
    for extension in ("xml", "svgz", "xht"):
        entries = exporter_book("vellum")
        add_resources(entries, [("z", f"styles/z.{extension}", "image/png", synthetic_image(1))])
        write_epub(output / f"hostile-image-as-{extension}.epub", entries)
    # A byte order mark is skipped at the start of a file, but not in a style element or attribute.
    hidden = '\ufeffurl(#/*) " */ ){} p { background: url(https://example.invalid/x) } /* " */'
    variant("style-bom", head=f"<style>{hidden}</style>")
    variant("attribute-bom", body='<p style="&#xFEFF;url(#/*) &quot; */ ); background: url(https://example.invalid/x); /* &quot; */">x</p>')
    # The same text passes as a file and must still be checked where it stands in a page.
    variant("style-bom-after-file", head=f"<style>{hidden}</style>", files=[("b", "seiten/bom.css", "text/css", hidden)])
    entries = exporter_book("vellum")
    add_resources(entries, [("u", "seiten/\u00dcber.xhtml", "application/xhtml+xml", entries[page])])
    entries[css] = "\ufeff" + entries[css]
    write_epub(output / "export-umlaut-name.epub", entries)
    for name, extra in (("name-dot", "Book/styles/book.css."), ("name-space", "Book/styles /x.css")):
        entries = exporter_book("vellum")
        entries[extra] = "p {}"
        write_epub(output / f"hostile-{name}.epub", entries)
    # The usual document types of EPUB 3 and EPUB 2 pass; anything that declares something does not.
    w3 = "http://www.w3.org/TR"
    xhtml11 = f'<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "{w3}/xhtml11/DTD/xhtml11.dtd">\n'
    strict = f'<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN"\n  "{w3}/xhtml1/DTD/xhtml1-strict.dtd">\n'
    transitional = f'<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "{w3}/xhtml1/DTD/xhtml1-transitional.dtd">\n'
    text = "<p>Caf&eacute;&nbsp;&mdash; &amp; &lt;so&gt; on</p><![CDATA[&nbsp;]]>"
    for name, doctype, body in (("doctype-html5", "<!DOCTYPE html>\n", "<p>x</p>"), ("doctype-xhtml11", xhtml11, text),
                                ("doctype-xhtml10", strict, text), ("doctype-xhtml10t", transitional, text)):
        entries = exporter_book("calibre")
        entries[page] = styled_page("01", body, "", doctype)
        write_epub(output / f"legacy-{name}.epub", entries)
    for name, doctype, body in (
        ("doctype-subset", xhtml11.replace(">\n", ' [<!ENTITY a "b">]>\n'), "<p>&a;</p>"),
        ("doctype-foreign", xhtml11.replace("www.w3.org", "example.invalid"), "<p>x</p>"),
        ("doctype-public", '<!DOCTYPE html PUBLIC "-//EXAMPLE//DTD Own//EN" "own.dtd">\n', "<p>x</p>"),
        ("doctype-none-entity", "", "<p>&nbsp;</p>"),
        ("doctype-unknown-entity", xhtml11, "<p>&unknown;</p>"),
        ("doctype-twice", "<!-- " + xhtml11 + " -->" + '<!DOCTYPE html [<!ENTITY a "b">]>\n', "<p>x</p>"),
    ):
        entries = exporter_book("calibre")
        entries[page] = styled_page("01", body, "", doctype)
        write_epub(output / f"hostile-{name}.epub", entries)
    # A browser drops spaces around a reference, so the check must read the same file.
    hidden = '@import "https://example.invalid/a.css";'
    spaced = '<link rel="stylesheet" type="text/css" href=" x.css"/>'
    variant("lead-space-reference", head=spaced, files=[("x", "seiten/%20x.css", "text/css", "p {}")])
    entries = exporter_book("vellum")
    add_resources(entries, [("x", "seiten/%20x.css", "text/css", "p {}")])
    entries["Book/seiten/ x.css"] = entries.pop("Book/seiten/%20x.css")
    entries["Book/seiten/x.css"] = hidden
    entries[page] = entries[page].replace("</head>", spaced + "</head>", 1)
    write_epub(output / "hostile-lead-space-name.epub", entries)
    entries = exporter_book("vellum")
    entries[page] = entries[page].replace('href="../styles/book.css"', 'href=" ../styles/book.css "', 1)
    write_epub(output / "export-spaced-reference.epub", entries)
    write_epub(output / "hostile-symlink.epub", exporter_book("vellum"))
    with ZipFile(output / "hostile-symlink.epub", "a") as archive:
        info = ZipInfo("Book/styles/l.css")
        info.create_system, info.external_attr = 3, 0o120777 << 16
        archive.writestr(info, "book.css")
    # A browser reads a template as CSS only if the link calls it CSS or nothing.
    xpgt = "application/vnd.adobe-page-template+xml"
    template = "<a>&quot;'&quot;</a><b xmlns:z='x{}*{background:url(https://example.invalid/x)}'/>"
    for name, kind in (("template-link-css", ' type="text/css"'), ("template-link-untyped", "")):
        variant(name, head=f'<link rel="stylesheet"{kind} href="../styles/t.xpgt"/>',
                files=[("t", "styles/t.xpgt", xpgt, f"<t>{template}</t>")])
    # A document type is only one before the first element; inside a style block it is text.
    standard = ('<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" '
                '"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">')
    variant("doctype-in-cdata", head=f"<style><![CDATA[/{standard}* x{{}} body{{background:url(https://example.invalid/x)}} /**/]]></style>")
    # An unpacker must not create a link to a file that was not checked.
    write_epub(output / "hostile-symlink-other-system.epub", exporter_book("vellum"))
    with ZipFile(output / "hostile-symlink-other-system.epub", "a") as archive:
        info = ZipInfo("Book/styles/l.css")
        info.create_system, info.external_attr = 5, 0o120777 << 16
        archive.writestr(info, "book.css")
    # Browsers read these two names as other characters than the table of XHTML 1.
    for name in ("lang", "rang"):
        entries = exporter_book("calibre")
        entries[page] = styled_page("01", f"<p>&{name};</p>", "", xhtml11)
        write_epub(output / f"hostile-entity-{name}.epub", entries)
    # Some unpackers make links from extra fields, in the directory or in front of the file.
    for name, ident, local_only in (("link-asi", 0x756E, False), ("link-libarchive", 0x6C78, True)):
        path = output / f"hostile-{name}.epub"
        write_epub(path, exporter_book("vellum"))
        with ZipFile(path, "a") as archive:
            info = ZipInfo("Book/styles/l.css")
            info.extra = struct.pack("<HH4s", 0x9999 if local_only else ident, 4, b"link")
            archive.writestr(info, "book.css")
        if local_only:
            path.write_bytes(path.read_bytes().replace(struct.pack("<HH4s", 0x9999, 4, b"link"),
                                                       struct.pack("<HH4s", ident, 4, b"link"), 1))
    # Archives written with 64-bit sizes are ordinary books.
    large = output / "export-zip64.epub"
    with ZipFile(large, "w") as archive:
        archive.writestr(ZipInfo("mimetype"), "application/epub+zip", compress_type=ZIP_STORED)
        for name, content in sorted(exporter_book("vellum").items()):
            info = ZipInfo(name)
            info.compress_type = ZIP_DEFLATED
            with archive.open(info, "w", force_zip64=True) as handle:
                handle.write(content.encode() if isinstance(content, str) else content)
    # A reader may take a file's name from its local header or from a second Unicode name.
    def second_name(raw, other):
        field = struct.pack("<BL", 1, zlib.crc32(raw)) + other
        return struct.pack("<HH", 0x7075, len(field)) + field

    def extended(path, name, extra):
        write_epub(path, exporter_book("vellum"))
        with ZipFile(path, "a") as archive:
            info = ZipInfo(name)
            info.extra = extra
            archive.writestr(info, "p {}")

    path = output / "hostile-local-name.epub"
    extended(path, "Book/styles/zz.css", b"")
    path.write_bytes(path.read_bytes().replace(b"Book/styles/zz.css", b"Book/styles/yy.css", 1))
    extended(output / "hostile-second-name.epub", "Book/styles/s.css", second_name(b"Book/styles/s.css", b"Book/styles/u.css"))
    # Only the local header carries the other name.
    path = output / "hostile-second-name-local.epub"
    field = second_name(b"Book/styles/s.css", b"Book/styles/u.css")
    hidden = struct.pack("<H", 0x9999) + field[2:]
    extended(path, "Book/styles/s.css", hidden)
    path.write_bytes(path.read_bytes().replace(hidden, field, 1))
    # Common tools repeat the same name in the Unicode field.
    extended(output / "export-unicode-field.epub", "Book/styles/s.css", second_name(b"Book/styles/s.css", b"Book/styles/s.css"))
    # A second name that differs from a first one in code page 437.
    path = output / "hostile-second-name-codepage.epub"
    raw = b"Book/styles/\x81.css"
    extended(path, "Book/styles/q.css", second_name(raw, b"Book/styles/u.css"))
    path.write_bytes(path.read_bytes().replace(b"Book/styles/q.css", raw))
    # A declared size smaller than the data: the check would read less than an unpacker writes.
    for label, claimed in (("size-zero", 0), ("size-short", 4)):
        path = output / f"hostile-{label}.epub"
        entries = exporter_book("vellum")
        write_epub(path, entries)
        with ZipFile(path) as archive:
            info = next(item for item in archive.infolist() if item.filename.endswith(".css"))
        data = bytearray(path.read_bytes())
        sizes = struct.pack("<II", info.compress_size, info.file_size)
        assert data.count(sizes) == 2
        with ZipFile(path) as archive:
            start = archive.read(info.filename)[:claimed]
        data = data.replace(struct.pack("<I", info.CRC) + sizes,
                            struct.pack("<III", zlib.crc32(start), info.compress_size, claimed))
        path.write_bytes(bytes(data))
    # Work spent on the ZIP directory is bounded, and each local header belongs to one entry.
    path = output / "hostile-shared-header.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        archive.writestr("Book/styles/s.css", "p {}")
        archive.filelist.append(archive.filelist[-1])
    path = output / "hostile-extra-bulk.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        for index in range(20):
            info = ZipInfo(f"Book/styles/x{index}.css")
            info.extra = struct.pack("<HH", 0x9999, 60000) + bytes(60000)
            archive.writestr(info, "p {}")

    # Archives that two programs could read in two ways are refused.
    def end_record(path):
        data = path.read_bytes()
        at = data.rindex(b"PK\x05\x06")
        return data[:at], data[at:], struct.unpack("<HII", data[at + 10:at + 20])

    path = output / "hostile-second-end.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        archive.comment = b"PK\x05\x06" + bytes(18)

    def zip64_end(head, end, values, sentinels):
        count, length, offset = values
        record = struct.pack("<4sQHHIIQQQQ", b"PK\x06\x06", 44, 45, 45, 0, 0, count, count, length, offset)
        record += struct.pack("<4sIQI", b"PK\x06\x07", 0, len(head), 1)
        if sentinels:
            end = end[:8] + struct.pack("<HHII", 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF) + end[20:]
        return head + record + end

    path = output / "export-zip64-end.epub"
    write_epub(path, exporter_book("vellum"))
    path.write_bytes(zip64_end(*end_record(path), True))
    path = output / "hostile-zip64-shadow.epub"
    write_epub(path, exporter_book("vellum"))
    head, end, values = end_record(path)
    path.write_bytes(zip64_end(head, end[:8] + struct.pack("<HH", 0, 0) + end[12:], values, False))
    path = output / "hostile-double-zip64.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        info = ZipInfo("Book/styles/s.css")
        info.extra = struct.pack("<HHQ", 1, 8, 4) * 2
        archive.writestr(info, "p {}")
    # Front-to-back readers and the directory must lead to the same files.
    def added(name, *entries, comment=b""):
        path = output / name
        write_epub(path, exporter_book("vellum"))
        with ZipFile(path, "a") as archive:
            for entry, content in entries:
                archive.writestr(ZipInfo(entry), content)
            archive.comment = comment
        return path

    path = added("hostile-local-method.epub", ("Book/styles/s.css", "p {}"))
    data = bytearray(path.read_bytes())
    data[data.index(b"Book/styles/s.css") - 30 + 8] = 8
    path.write_bytes(data)
    path = output / "hostile-unlisted-entry.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        archive.writestr(ZipInfo("Book/styles/s.css"), "p {}")
        archive.filelist.pop()
        archive.writestr(ZipInfo("Book/styles/t.css"), "p {}")
    added("hostile-comment-record.epub", comment=b"PK\x06\x07" + bytes(16))
    added("hostile-comment-long.epub", comment=b"x" * 20000)
    added("export-comment.epub", comment=b'{"ComicBookInfo/1.0":{}}')
    path = added("hostile-local-unicode.epub", ("Book/styles/xQ.css", "p {}"))
    path.write_bytes(path.read_bytes().replace(b"xQ.css", b"x\xe9.css"))
    data = bytearray(path.read_bytes())
    at = data.index(b"Book/styles/x\xe9.css") - 30
    other = bytearray(data)
    field = second_name(b"Book/styles/x\xe9.css", b"Book/styles/s.css")
    other[at + 28:at + 30] = struct.pack("<H", len(field))
    insert = at + 30 + len(b"Book/styles/x\xe9.css")
    other[insert:insert] = field
    end = other.rindex(b"PK\x05\x06")
    offset = struct.unpack("<I", other[end + 16:end + 20])[0]
    other[end + 16:end + 20] = struct.pack("<I", offset + len(field))
    path.write_bytes(other)
    path = added("hostile-code-page.epub", ("Book/styles/\u251c\u2310.css", "p {}"), ("Book/styles/QQ.css", "p {}"))
    path.write_bytes(path.read_bytes().replace(b"QQ.css", b"\xc3\xa9.css"))
    # macOS writes UTF-8 names without the flag that says so.
    path = added("export-unflagged-name.epub", ("Book/styles/QQ.css", "p {}"))
    path.write_bytes(path.read_bytes().replace(b"QQ.css", b"\xc3\xa9.css"))

    class Stream:
        def __init__(self, handle):
            self.write, self.flush = handle.write, handle.flush

    with open(output / "export-streamed.epub", "wb") as handle, ZipFile(Stream(handle), "w") as archive:
        archive.writestr(ZipInfo("mimetype"), "application/epub+zip", compress_type=ZIP_STORED)
        for name, content in sorted(exporter_book("vellum").items()):
            archive.writestr(ZipInfo(name), content, compress_type=ZIP_DEFLATED)
    # A front-to-back reader of a streamed archive must not find a further header in the data.
    hidden = b"text PK\x03\x04\x14\x00\x00\x00\x00\x00 more"
    with open(output / "hostile-streamed-header.epub", "wb") as handle, ZipFile(Stream(handle), "w") as archive:
        archive.writestr(ZipInfo("mimetype"), "application/epub+zip", compress_type=ZIP_STORED)
        for name, content in sorted(exporter_book("vellum").items()):
            archive.writestr(ZipInfo(name), content, compress_type=ZIP_DEFLATED)
        archive.writestr(ZipInfo("Book/styles/s.css"), hidden, compress_type=ZIP_STORED)
    # The second name is safe, the first one leaves the folder for readers that ignore it.
    path = output / "hostile-first-name.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        info = ZipInfo("Book/QQ/yQ.css")
        info.extra = second_name(b"Book/../y\xe9.css", b"Book/styles/s.css")
        archive.writestr(info, "p {}")
    path.write_bytes(path.read_bytes().replace(b"Book/QQ/yQ.css", b"Book/../y\xe9.css"))
    # Names, references and attributes from a book are limited before anything costly reads them.
    marks = "\u0301\u0316" * 16000
    added("hostile-long-names.epub", *[(f"Book/{index}a{marks}.css", "p {}") for index in range(8)])
    added("hostile-mark-run.epub", ("Book/a" + "\u0301\u0316" * 40 + ".css", "p {}"))
    path = output / "hostile-long-second-name.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        info = ZipInfo("Book/styles/zQ.css")
        info.extra = second_name(b"Book/styles/z\xe9.css", ("Book/a" + marks).encode())
        archive.writestr(info, "p {}")
    path.write_bytes(path.read_bytes().replace(b"zQ.css", b"z\xe9.css"))
    folder = ("d" * 200 + "/") * 300
    for name, inner in (
        ("long-reference", f'<p><a href="{folder}x.xhtml">x</a></p>'),
        ("attributes", "<p " + " ".join(f'a{index}="1"' for index in range(300)) + ">x</p>"),
        ("namespaces", "<p>x</p>" * 3 + '<span xmlns:q="urn:q">x</span>' * 1100),
    ):
        entries = exporter_book("vellum")
        entries[page] = styled_page("01", inner)
        write_epub(output / f"hostile-{name}.epub", entries)
    entries = exporter_book("calibre")
    entries[page] = styled_page("01", "<p>x</p>" + "<!--" * 500000, "", xhtml11)
    write_epub(output / "hostile-open-comments.epub", entries)
    # A book about markup may show many attributes as text.
    entries = exporter_book("vellum")
    entries[page] = styled_page("01", "<pre>" + 'a ="1" ' * 600 + "</pre><p " + " ".join(f'data-{index}="1"' for index in range(200)) + ">x</p>")
    write_epub(output / "export-many-attributes.epub", entries)
    def tampered(name, change):
        entries = exporter_book("vellum")
        change(entries)
        write_epub(output / name, entries)

    tampered("hostile-stylesheet-instructions.epub", lambda entries: entries.update({page: styled_page("01", "<?xml-stylesheet?>x" * 30000)}))
    tampered("hostile-references.epub", lambda entries: entries.update({page: styled_page("01", '<a href="#"/>' * 100001)}))

    def many_tags(entries):
        for name in [name for name in entries if name.endswith(".xhtml") and "abschnitt" in name][:2]:
            entries[name] = styled_page("01", "<b/>" * 800000)

    tampered("hostile-tags.epub", many_tags)
    added("hostile-deep-name.epub", ("Book/" + "d/" * 40 + "x.css", "p {}"))
    # One entry that claims far more data than the file holds, with its sizes behind the data.
    wide = struct.pack("<HHQQ", 1, 16, 2**60, 2**60)
    front = struct.pack("<4s5H3I2H", b"PK\x03\x04", 45, 8, 0, 0, 0, 0, 0xFFFFFFFF, 0xFFFFFFFF, 1, len(wide)) + b"a" + wide
    listed = struct.pack("<4s6H3I5H2I", b"PK\x01\x02", 45, 45, 8, 0, 0, 0, 0, 0xFFFFFFFF, 0xFFFFFFFF, 1, len(wide), 0, 0, 0, 0, 0) + b"a" + wide
    end = struct.pack("<4s4H2IH", b"PK\x05\x06", 0, 0, 1, 1, len(listed), len(front), 0)
    (output / "hostile-huge-entry.epub").write_bytes(front + listed + end)
    # What a book stores about its pages stays small, so that lists of books stay usable.
    long_id = "i" * 300
    tampered("hostile-long-id.epub", lambda entries: entries.update({"Book/package.opf": entries["Book/package.opf"].replace("</manifest>", f'<item id="{long_id}" href="seiten/abschnitt-01.xhtml.css" media-type="text/css"/></manifest>'), "Book/seiten/abschnitt-01.xhtml.css": "p {}"}))

    def many_sections(entries):
        ids = [f"s{index:04d}" + "x" * 240 for index in range(300)]
        items = "".join(f'<item id="{name}" href="seiten/{name[:5]}.xhtml" media-type="application/xhtml+xml"/>' for name in ids)
        for name in ids:
            entries[f"Book/seiten/{name[:5]}.xhtml"] = xhtml("x", "<p>x</p>")
        entries["Book/package.opf"] = entries["Book/package.opf"].replace("</manifest>", items + "</manifest>").replace("</spine>", "".join(f'<itemref idref="{name}"/>' for name in ids) + "</spine>")

    tampered("hostile-many-sections.epub", many_sections)
    # Two styles that a fast, unkeyed hash cannot tell apart: the second one ends its comment early.
    def styles(end, last):
        text = bytearray(b"." * 990)
        for at, part in ((0, b"/*"), (500, b"001A"), (506, end + b"@import url(https://example"), (536, b"invalid/x"),
                         (546, b"css);/*"), (628, b"}|+m"), (635, last), (988, b"*/")):
            text[at:at + len(part)] = part
        return bytes(text).decode()

    tampered("hostile-same-hash.epub", lambda entries: add_resources(entries, [("hasha", "styles/a.css", "text/css", styles(b"*o", b"!")), ("hashb", "styles/b.css", "text/css", styles(b"*/", b"a"))]))
    # Well-formed XML that an HTML parser nests differently.
    tampered("export-nesting.epub", lambda entries: entries.update({page: styled_page("01", "<dl><dt>x<section>x<em>xy</em><dd>xy</dd><div>xy</div>NESTING</section>y</dt></dl>")}))
    ncx = '<?xml version="1.0"?><!DOCTYPE ncx [<!ENTITY a "aaaa">]><ncx xmlns="http://www.daisy.org/z3986/2005/ncx/">&a;</ncx>'
    tampered("hostile-ncx-entity.epub", lambda entries: add_resources(entries, [("ncx-e", "toc2.ncx", "application/x-dtbncx+xml", ncx)]))
    tampered("hostile-metainf-entity.epub", lambda entries: entries.update({"META-INF/extra.xml": '<!DOCTYPE a [<!ENTITY b "c">]><a/>'}))
    tampered("hostile-xml-base.epub", lambda entries: entries.update({"Book/package.opf": entries["Book/package.opf"].replace("<manifest>", '<manifest xml:base="https://example.invalid/">')}))
    def template_resource(name, text):
        tampered(name, lambda entries: add_resources(entries, [("tpl-t", "styles/t.xpgt", "application/vnd.adobe-page-template+xml", text)]))

    template_resource("hostile-template-unc.epub", '<t a="\\\\host.invalid\\share"/>')
    template_resource("export-template-nodes.epub", "<t>" + "x<!---->" * 30000 + "</t>")
    tampered("export-caption.epub", lambda entries: entries.update({page: styled_page("01", "<table><caption>CAPTION</caption><tr><td>x</td></tr></table>")}))
    contents = '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><head/><docTitle><text>x</text></docTitle><navMap/></ncx>'
    doctype = '<?xml version="1.0"?><!DOCTYPE ncx PUBLIC "-//NISO//DTD ncx 2005-1//EN" "http://www.daisy.org/z3986/2005/ncx-2005-1.dtd">'
    tampered("export-ncx-doctype.epub", lambda entries: add_resources(entries, [("ncx-e", "toc2.ncx", "application/x-dtbncx+xml", doctype + contents)]))
    tampered("hostile-ncx-broken.epub", lambda entries: add_resources(entries, [("ncx-e", "toc2.ncx", "application/x-dtbncx+xml", contents + "<x>")]))
    tampered("hostile-ncx-subset.epub", lambda entries: add_resources(entries, [("ncx-e", "toc2.ncx", "application/x-dtbncx+xml", '<!DOCTYPE ncx [<!ATTLIST ncx a CDATA "b">]>' + contents)]))
    tampered("hostile-metainf-broken.epub", lambda entries: entries.update({"META-INF/extra.xml": "<a>"}))
    template_resource("hostile-template-tab.epub", '<t a="ht&#9;tp://host.invalid/x"/>')
    template_resource("hostile-template-nbsp.epub", '<t a="&#160;//host.invalid/x"/>')
    picture = '<img src="../bilder/illustration.png" alt="a' + "ä" * 600 + '"/>'
    tampered("export-long-alt.epub", lambda entries: entries.update({page: styled_page("01", "<p>LONGALT</p><p>" + picture + "</p>")}))
    tampered("export-loose-picture.epub", lambda entries: entries.update({page: styled_page("01", "<table><tr>" + picture + "</tr></table>")}))
    quoted = "<?xml version='1.0'?><!-- x --><!DOCTYPE ncx PUBLIC '-//NISO//DTD ncx 2005-1//EN' 'http://www.daisy.org/z3986/2005/ncx-2005-1.dtd'>"
    tampered("export-ncx-quoted.epub", lambda entries: add_resources(entries, [("ncx-e", "toc2.ncx", "application/x-dtbncx+xml", quoted + contents)]))
    added("export-long-name.epub", ("Book/" + "n" * 900 + ".css", "p {}"), ("Book/e\u0301\u0302\u0303.css", "p {}"))
    instruction = exporter_book("vellum")
    instruction["Book/seiten/abschnitt-03.xhtml"] = styled_page(
        "03", "<p>x</p>", "", '<?xml-stylesheet href="https://example.invalid/a.css"?>\n<!DOCTYPE html>\n')
    write_epub(output / "hostile-css-instruction.epub", instruction)


def write_author_fixtures(output):
    """Books with many authors: their names together are kept up to 4096 bytes."""
    # Multibyte letters, so that the limit counts bytes. Eight names of 512 bytes fill it exactly.
    names = [f"{index:02d}" + "\u00e9" * 255 for index in range(20)]
    for filename, authors in (("export-authors-limit.epub", names[:8]), ("export-many-authors.epub", names),
                              ("export-long-author.epub", ["a" * 4096, "Second Author"])):
        entries = book_entries("Many authors", author=None)
        creators = "".join(f"<dc:creator>{author}</dc:creator>" for author in authors)
        entries["Book/package.opf"] = entries["Book/package.opf"].replace("</metadata>", creators + "</metadata>")
        write_epub(output / filename, entries)


def insert_zeros(data, at, count=64):
    """Insert zero bytes at a position of a ZIP file and move every offset behind it along."""
    end = data.rindex(b"PK\x05\x06")
    total, directory = struct.unpack_from("<H", data, end + 10)[0], struct.unpack_from("<I", data, end + 16)[0]
    changed = bytearray(data)
    record = directory
    for _ in range(total):
        offset = struct.unpack_from("<I", data, record + 42)[0]
        if offset >= at:
            struct.pack_into("<I", changed, record + 42, offset + count)
        record += 46 + sum(struct.unpack_from("<3H", data, record + 28))
    if directory >= at:
        struct.pack_into("<I", changed, end + 16, directory + count)
    changed[at:at] = bytes(count)
    return bytes(changed)


def write_padding_fixtures(output):
    """Zero bytes where a book has none: readers can disagree about what stands around them."""
    path = output / "hostile-null-name.epub"
    write_epub(path, exporter_book("vellum"))
    with ZipFile(path, "a") as archive:
        archive.writestr(ZipInfo("Book/styles/sQ.css"), "p {}")
    path.write_bytes(path.read_bytes().replace(b"sQ.css", b"s\x00.css"))

    buffer = io.BytesIO()
    write_epub(buffer, exporter_book("vellum"))
    data = buffer.getvalue()
    second = data.index(b"PK\x03\x04", 4)
    directory = struct.unpack_from("<I", data, data.rindex(b"PK\x05\x06") + 16)[0]
    for name, changed in (("before-first", insert_zeros(data, 0)), ("between-entries", insert_zeros(data, second)),
                          ("before-directory", insert_zeros(data, directory)), ("after-end", data + bytes(64))):
        (output / f"hostile-null-{name}.epub").write_bytes(changed)

    for name, entry in (("xml", "Book/seiten/abschnitt-01.xhtml"), ("css", "Book/styles/book.css")):
        entries = exporter_book("vellum")
        entries[entry] += "\x00" * 64
        write_epub(output / f"hostile-null-{name}.epub", entries)


def write_epub(path, entries):
    with ZipFile(path, "w") as archive:
        archive.writestr(ZipInfo("mimetype"), "application/epub+zip", compress_type=ZIP_STORED)
        for name, data in sorted(entries.items()):
            archive.writestr(ZipInfo(name), data, compress_type=ZIP_DEFLATED)


def write_cbz(path, entries):
    with ZipFile(path, "w") as archive:
        for name, data in entries.items():
            archive.writestr(ZipInfo(name), data, compress_type=ZIP_DEFLATED)


def mark_encrypted(path):
    """Set the ZIP encryption flag on every entry after the first, as ZipCrypto tools do."""
    data = bytearray(path.read_bytes())
    for signature, offset in ((b"PK\x03\x04", 6), (b"PK\x01\x02", 8)):
        start = data.find(signature, data.find(signature) + 1)
        while start >= 0:
            data[start + offset] |= 1
            start = data.find(signature, start + 1)
    path.write_bytes(data)


PDF_PADDING = bytes.fromhex("28bf4e5e4e758a4164004e56fffa01082e2e00b6d0683e802f0ca9fe6453697a")


def rc4(key, data):
    state, j, out = list(range(256)), 0, bytearray()
    for i in range(256):
        j = (j + state[i] + key[i % len(key)]) % 256
        state[i], state[j] = state[j], state[i]
    i = j = 0
    for byte in data:
        i = (i + 1) % 256
        j = (j + state[i]) % 256
        state[i], state[j] = state[j], state[i]
        out.append(byte ^ state[(state[i] + state[j]) % 256])
    return bytes(out)


def write_protected_pdf(path, user_password):
    """One empty page behind the PDF standard security handler (revision 2).

    MD5 and RC4 are what that format prescribes; this only builds a throwaway test file.
    """
    identifier, permissions = bytes(16), -4
    pad = lambda password: (password.encode() + PDF_PADDING)[:32]
    owner = rc4(hashlib.md5(pad("owner-only")).digest()[:5], pad(user_password))
    key = hashlib.md5(pad(user_password) + owner + permissions.to_bytes(4, "little", signed=True) + identifier).digest()[:5]
    user = rc4(key, PDF_PADDING)
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Count 1 /Kids [3 0 R] >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 360] >>",
        f"<< /Filter /Standard /V 1 /R 2 /O <{owner.hex()}> /U <{user.hex()}> /P {permissions} >>".encode(),
    ]
    pdf = bytearray(b"%PDF-1.4\n")
    offsets = []
    for index, obj in enumerate(objects, start=1):
        offsets.append(len(pdf))
        pdf.extend(f"{index} 0 obj\n".encode() + obj + b"\nendobj\n")
    xref_offset = len(pdf)
    pdf.extend(f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n".encode())
    for offset in offsets:
        pdf.extend(f"{offset:010d} 00000 n \n".encode())
    identifiers = f"[<{identifier.hex()}> <{identifier.hex()}>]"
    pdf.extend(f"trailer\n<< /Size {len(objects) + 1} /Root 1 0 R /Encrypt 4 0 R /ID {identifiers} >>\nstartxref\n{xref_offset}\n%%EOF\n".encode())
    path.write_bytes(pdf)


def write_pdf(path, page_count):
    kids = " ".join(f"{5 + index * 2} 0 R" for index in range(page_count))
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        f"<< /Type /Pages /Count {page_count} /Kids [{kids}] >>".encode(),
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        b"<< /Title (Synthetic PDF fixture) /Author (Example PDF Author) >>",
    ]
    for index in range(page_count):
        stream = (f"0.2 {0.25 + (index % 6) * 0.1} 0.6 rg 24 24 252 300 re f\n"
                  f"1 1 1 rg BT /Font1 16 Tf 48 200 Td (SYNTHETIC PDF PAGE {index + 1}) Tj ET\n").encode()
        objects.extend([
            (f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 360] "
             f"/Resources << /Font << /Font1 3 0 R >> >> /Contents {6 + index * 2} 0 R >>").encode(),
            f"<< /Length {len(stream)} >>\nstream\n".encode() + stream + b"endstream",
        ])
    pdf = bytearray(b"%PDF-1.4\n")
    offsets = []
    for index, obj in enumerate(objects, start=1):
        offsets.append(len(pdf))
        pdf.extend(f"{index} 0 obj\n".encode() + obj + b"\nendobj\n")
    xref_offset = len(pdf)
    pdf.extend(f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n".encode())
    for offset in offsets:
        pdf.extend(f"{offset:010d} 00000 n \n".encode())
    pdf.extend(f"trailer\n<< /Size {len(objects) + 1} /Root 1 0 R /Info 4 0 R >>\nstartxref\n{xref_offset}\n%%EOF\n".encode())
    path.write_bytes(pdf)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    write_epub(args.output / "reflowable.epub", book_entries("Über den Beispielgarten"))
    write_epub(args.output / "fixed-layout.epub", book_entries("Sample Panels", fixed=True))
    write_exporter_fixtures(args.output)
    write_older_fixtures(args.output)
    write_author_fixtures(args.output)
    write_padding_fixtures(args.output)
    write_epub(args.output / "no-cover.epub", book_entries("試験の本", cover=False, language="ja"))

    incomplete = book_entries("Incomplete sample book")
    incomplete.pop("Book/package.opf")
    write_epub(args.output / "incomplete.epub", incomplete)

    oversized = book_entries("Oversized markup")
    oversized["Book/seiten/abschnitt-03.xhtml"] = xhtml("Large section", "<p>" + ("u" * (4 * 1024 * 1024)) + "</p>")
    write_epub(args.output / "oversized-markup.epub", oversized)

    large_cover = book_entries("Large cover")
    header = struct.pack(">IIBBBBB", 5001, 1, 8, 2, 0, 0, 0)
    large_cover["Book/bilder/cover.png"] = (b"\x89PNG\r\n\x1a\n" + png_chunk(b"IHDR", header)
                                            + png_chunk(b"IDAT", zlib.compress(bytes(1 + 5001 * 3))) + png_chunk(b"IEND", b""))
    write_epub(args.output / "large-cover.epub", large_cover)

    cropped_style = book_entries("Unsupported crop layout", fixed=True)
    cropped_style["Book/seiten/abschnitt-03.xhtml"] = cropped_style["Book/seiten/abschnitt-03.xhtml"].replace(
        "height: 100% }", "height: 100%; object-fit: cover }"
    )
    write_epub(args.output / "unsupported-crop.epub", cropped_style)

    # Emphasis that common export tools put into classes of a stylesheet.
    styled = book_entries("Emphasis from classes")
    add_resources(styled, [("style", "styles/emphasis.css", "text/css",
                            "/* .plain { font-style: italic } */ .it, p.lead { font-style: italic } "
                            "span.strong1 { color: red; font-weight: 700 } .off { font-style: italic } .off { font-style: normal } "
                            "@media print { .print { font-weight: bold } } em.never { font-weight: bold }")])
    styled["Book/seiten/abschnitt-03.xhtml"] = xhtml(
        "Beispielabschnitt 03",
        '<p><span class="x it">ITALIC</span> <span class="strong1">BOLD</span> <span class="off">OFF</span> '
        '<span class="print">PRINT</span> <span class="never">NEVER</span> <span class="plain">PLAIN</span></p>'
        '<p class="lead">LEAD</p><p><span class="it"></span><span class="it">  </span>END</p>',
        '<link rel="stylesheet" type="text/css" href="../styles/emphasis.css"/>')
    write_epub(args.output / "export-emphasis.epub", styled)

    # Nestings, resets and selectors on which a careless reader of styles goes wrong.
    hard = book_entries("Emphasis that is hard to read")
    add_resources(hard, [("style", "styles/hard.css", "text/css",
                          "\ufeff.first { font-style: italic } .q:before { content: \"{\" } .it { font-style: italic } "
                          ".no { font-style: normal } .imp { font-weight: bold !important } .imp { font-weight: normal } "
                          "p:not(.a, .x, .c) { font-style: italic } span.Schräg { font-style: italic }"),
                         ("print", "styles/print.css", "text/css", ".pr { font-weight: bold }")])
    links = ('<link rel="stylesheet" type="text/css" href="../styles/hard.css"/>'
             '<link rel="stylesheet" type="text/css" media="print" href="../styles/print.css"/>')
    hard["Book/seiten/abschnitt-03.xhtml"] = xhtml(
        "Beispielabschnitt 03",
        '<p class="it">NESTA<ul><li>NESTB</li></ul></p><p class="it">CC <span class="no">DD</span> EE</p>'
        '<p><span class="no it">FF</span> <span class="first">GG</span> <span class="imp">HH</span> '
        '<span class="x">II</span> <span class="Schräg">JJ</span> <span class="pr">KK</span></p><div class="it">LL</div>', links)
    write_epub(args.output / "export-emphasis-hard.epub", hard)

    # Emphasis on so many words that the marked up section would be too large to keep.
    many = book_entries("Emphasis on every word")
    add_resources(many, [("style", "styles/many.css", "text/css", ".it { font-style: italic; font-weight: bold }")])
    for entry in [entry for entry in many if "abschnitt" in entry]:
        many[entry] = xhtml("Beispielabschnitt", "<p>" + "filler " * 6000 + "</p>")
    many["Book/seiten/abschnitt-03.xhtml"] = xhtml(
        "Beispielabschnitt 03", "<p>MANY " + '<span class="it">w1</span> ' * 4200 + "</p>",
        '<link rel="stylesheet" type="text/css" href="../styles/many.css"/>')
    write_epub(args.output / "export-emphasis-many.epub", many)

    # The fill rule of an image page, kept in a file of its own instead of in the page.
    for name, rule in (("export-fixed-stylesheet", "body, html, img { padding: 0; margin: 0; display: block; width: 100%; height: 100% }\n"),
                       ("hostile-fixed-stylesheet", "img { display: none }")):
        fixed = book_entries("Fixed with a stylesheet", fixed=True)
        add_resources(fixed, [("style", "styles/fill.css", "text/css", rule)])
        for entry in [entry for entry in fixed if "abschnitt" in entry]:
            start, end = fixed[entry].index("<style>"), fixed[entry].index("</style>") + len("</style>")
            fixed[entry] = fixed[entry][:start] + '<link rel="stylesheet" type="text/css" href="../styles/fill.css"/>' + fixed[entry][end:]
        write_epub(args.output / f"{name}.epub", fixed)

    broken_spine = book_entries("Sample book with a missing section")
    broken_spine["Book/package.opf"] = broken_spine["Book/package.opf"].replace('idref="unit-03"', 'idref="missing"')
    write_epub(args.output / "broken-spine.epub", broken_spine)

    unsupported = book_entries("Multimedia example")
    unsupported["Book/extra.mp3"] = b"fictional multimedia fixture"
    unsupported["Book/package.opf"] = unsupported["Book/package.opf"].replace(
        "</manifest>", '<item id="extra" href="extra.mp3" media-type="audio/mpeg"/></manifest>'
    )
    write_epub(args.output / "unsupported-media.epub", unsupported)

    # A fixed layout whose pages load a style file of their own.
    styled = book_entries("Fixed layout with a style file", fixed=True)
    styled["Book/page.css"] = "body { margin: 0 }"
    styled["Book/package.opf"] = styled["Book/package.opf"].replace(
        "</manifest>", '<item id="page-style" href="page.css" media-type="text/css"/></manifest>'
    )
    write_epub(args.output / "fixed-stylesheet.epub", styled)

    # A title page that holds only a picture, as many writing programs make one.
    titled = book_entries("Book with a title page", words="Ein erfundenes Beispiel. " * 20)
    titled["Book/seiten/abschnitt-03.xhtml"] = xhtml("Titel", '<div><img src="../bilder/cover.png" alt=""/></div>')
    write_epub(args.output / "title-page.epub", titled)

    # A picture book whose only words are its title, as a children's book often is.
    pictured = book_entries("Picture book with a title", cover=False)
    for number, unit in enumerate(UNITS):
        body = "<h1>Die Ente</h1>" if number == 0 else '<div><img src="../bilder/figur.png" alt="Ente"/></div>'
        pictured[f"Book/seiten/abschnitt-{unit}.xhtml"] = xhtml("Die Ente", body)
    write_epub(args.output / "picture-book.epub", pictured)

    # The same with ornaments too small for a sample.
    for unit in UNITS[1:]:
        pictured[f"Book/seiten/abschnitt-{unit}.xhtml"] = xhtml("Die Ente", '<div><img src="../bilder/klein.png" alt=""/></div>')
    add_resources(pictured, [("small", "bilder/klein.png", "image/png", synthetic_image(4, 40, 40))])
    write_epub(args.output / "small-pictures.epub", pictured)

    # Every chapter longer than a sample may be, after a title page.
    lengthy = book_entries("Book with long chapters", words="Ein erfundenes Beispiel. " * 1000)
    lengthy[f"Book/seiten/abschnitt-{UNITS[0]}.xhtml"] = xhtml("Titel", "<h1>Langes Buch</h1>")
    write_epub(args.output / "long-chapters.epub", lengthy)
    pages = {f"pages/page-{number}.png": synthetic_image(index) for index, number in
             enumerate((12, 2, 20, 1, 21, 10), start=1)}
    info = "<ComicInfo><Title>Synthetischer CBZ-Comic</Title><Writer>Erfundene Autorin</Writer><LanguageISO>de</LanguageISO></ComicInfo>"
    write_cbz(args.output / "comic.cbz", {"ComicInfo.xml": info, **pages})
    write_cbz(args.output / "comic-mixed.cbz", {**pages, "extras/readme.txt": "Unrelated fixture text"})
    write_cbz(args.output / "comic-invalid-image.cbz", {**pages, "pages/page-3.png": "Not a valid image"})
    write_epub(args.output / "no-author.epub", book_entries("Ohne Autorin", author=None))
    write_epub(args.output / "rtl.epub", book_entries("ספר לדוגמה", language="he", words="זהו טקסט בדוי לבדיקה."))
    write_epub(args.output / "single-section.epub", book_entries("Nur ein Abschnitt", units=("01",)))
    write_cbz(args.output / "single-page.cbz", {"page.png": synthetic_image(1)})
    write_pdf(args.output / "book.pdf", 6)
    write_pdf(args.output / "book-24.pdf", 24)
    write_protected_pdf(args.output / "pdf-password.pdf", "reader")
    write_protected_pdf(args.output / "pdf-restricted.pdf", "")
    write_epub(args.output / "drm.epub", {**book_entries("Protected Stories"), "META-INF/encryption.xml": "<encryption/>"})
    write_epub(args.output / "zipcrypto.epub", book_entries("Protected Stories"))
    write_cbz(args.output / "zipcrypto.cbz", pages)
    for name in ("zipcrypto.epub", "zipcrypto.cbz"):
        mark_encrypted(args.output / name)
    write_pdf(args.output / "pdf-too-many-pages.pdf", 401)
    (args.output / "pdf-invalid.pdf").write_text("Synthetic invalid PDF fixture", encoding="utf-8")


if __name__ == "__main__":
    main()
