"""Check one marked copy against the file it was made from."""

import sys
import zipfile
from xml.dom import minidom

source, marked, code = sys.argv[1:4]
with zipfile.ZipFile(source) as before, zipfile.ZipFile(marked) as after:
    assert after.testzip() is None, "broken archive"
    assert after.comment == ("publileaf-copy " + code).encode(), "no code in the archive"
    old, new = set(before.namelist()), set(after.namelist())
    assert old <= new, "a file of the book is missing"
    added = sorted(new - old)
    if marked.endswith(".cbz"):
        assert len(added) == 1 and added[0].endswith("~owner.png"), added
        for name in old:
            data = after.read(name)
            if name.lower().endswith((".jpg", ".jpeg", ".png", ".webp")):
                assert data == before.read(name) + b"\npublileaf-copy " + code.encode() + b"\n", "no code in page " + name
            else:
                assert data == before.read(name), name
        assert after.read(added[0]).startswith(b"\x89PNG"), "owner page is no picture"
    else:
        assert before.namelist()[0] == after.namelist()[0] == "mimetype"
        assert after.getinfo("mimetype").compress_type == zipfile.ZIP_STORED
        assert len(added) == 1 and added[0].endswith("publileaf-owner.xhtml"), added
        page = after.read(added[0]).decode()
        minidom.parseString(page)
        assert code in page and 'xml:lang="' in page
        package = [name for name in new if name.endswith(".opf")][0]
        opf = after.read(package).decode()
        document = minidom.parseString(opf)
        assert "urn:publileaf:copy:" + code in opf
        items = document.getElementsByTagNameNS("*", "itemref")
        assert items[-1].getAttribute("idref") == "publileaf-owner", "owner page is not last"
        hidden = [name for name in old if name.endswith((".xhtml", ".html")) and code.encode() in after.read(name)]
        assert hidden, "no hidden mark"
        for name in hidden:
            assert after.read(name).startswith(before.read(name)), "content changed: " + name
            minidom.parseString(after.read(name))
