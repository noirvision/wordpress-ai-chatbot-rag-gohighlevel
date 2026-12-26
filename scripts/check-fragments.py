#!/usr/bin/env python3
"""Checks the knowledge base of the chat against the Markdown sources of the pages.

Usage:
    check-fragments.py <sources-dir> <fragments.json> [<page-content-dir>]

<sources-dir>       one <slug>.md per page
<fragments.json>    output of: wp kestrel-assistant fragments --format=json
<page-content-dir>  optional: one <slug>.html per page with the stored content of
                    the page (post_content). Photo captions and alt texts are
                    read from these files.

It checks that
  1. every paragraph and every list item of every source file is inside a
     fragment of the same page (a line that is only a link is a button and is
     left out);
  2. every heading of the source names a fragment of that page;
  3. every line of every fragment comes from the source of its page, so no
     text of another kind (a caption, a button) got in;
  4. no photo caption and no alt text is inside any fragment.

Exit code 1 means a difference.
"""
import json
import os
import re
import sys
from html.parser import HTMLParser


def norm(text):
    text = text.replace("\u00a0", " ")
    return re.sub(r"\s+", " ", text).strip()


def plain(md):
    """Markdown inline markup to plain text."""
    md = re.sub(r"\[([^\]]*)\]\([^)]*\)", r"\1", md)
    md = re.sub(r"\*\*(.+?)\*\*", r"\1", md)
    md = re.sub(r"(?<!\*)\*(?!\*)(.+?)\*", r"\1", md)
    return norm(md)


def read_source(path):
    """Returns (headings, units, buttons): units are paragraphs and list items."""
    headings, units, buttons = [], [], []
    para = []

    def flush():
        if para:
            units.append(("p", plain(" ".join(para))))
            para.clear()

    for raw in open(path, encoding="utf-8").read().splitlines():
        line = raw.strip()
        if not line:
            flush()
            continue
        m = re.match(r"(#{1,6})\s+(.*)$", line)
        if m:
            flush()
            headings.append((len(m.group(1)), plain(m.group(2))))
            continue
        m = re.match(r"(?:[-*+]|\d+[.)])\s+(.*)$", line)
        if m:
            flush()
            units.append(("li", plain(m.group(1))))
            continue
        if re.fullmatch(r"\[[^\]]*\]\([^)]*\)", line) and not para:
            buttons.append(plain(line))
            continue
        para.append(line)
    flush()
    return headings, units, buttons


class Captions(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.found = []
        self.depth = 0
        self.text = []

    def handle_starttag(self, tag, attrs):
        if tag == "figcaption":
            self.depth += 1
            self.text = []
        if tag == "img":
            alt = dict(attrs).get("alt") or ""
            if norm(alt):
                self.found.append(("alt", norm(alt)))

    def handle_endtag(self, tag):
        if tag == "figcaption" and self.depth:
            self.depth -= 1
            if norm("".join(self.text)):
                self.found.append(("caption", norm("".join(self.text))))

    def handle_data(self, data):
        if self.depth:
            self.text.append(data)


def main():
    if len(sys.argv) not in (3, 4):
        sys.exit(__doc__)
    src_dir, frag_file = sys.argv[1], sys.argv[2]
    html_dir = sys.argv[3] if len(sys.argv) == 4 else None
    fragments = json.load(open(frag_file, encoding="utf-8"))
    by_slug = {}
    for f in fragments:
        by_slug.setdefault(f["slug"], []).append(f)

    problems = 0
    total_units = 0
    total_fragments = 0
    print("| Page | Source paragraphs and list items | Found in fragments | Headings | Fragments | Fragment lines not from the source |")
    print("|---|---|---|---|---|---|")
    slugs = sorted(os.path.splitext(n)[0] for n in os.listdir(src_dir) if n.endswith(".md"))
    for slug in slugs:
        headings, units, buttons = read_source(os.path.join(src_dir, slug + ".md"))
        frs = by_slug.get(slug, [])
        texts = [norm(f["text"]) for f in frs]
        lines = [norm(l) for f in frs for l in f["text"].split("\n")]
        sections = [norm(f["section"]) for f in frs]

        missing = [u for kind, u in units if not any(u in t for t in texts)]
        missing_h = [h for level, h in headings if h not in sections]

        source_units = {u for kind, u in units}
        foreign = []
        for line in lines:
            bare = re.sub(r"^(?:- |\d+\. )", "", line)
            if line not in source_units and bare not in source_units:
                foreign.append(line)
        button_lines = [b for b in buttons if b in lines]

        total_units += len(units)
        total_fragments += len(frs)
        problems += len(missing) + len(missing_h) + len(foreign) + len(button_lines)
        print("| %s | %d | %d | %d of %d | %d | %d |" % (slug, len(units), len(units) - len(missing), len(headings) - len(missing_h), len(headings), len(frs), len(foreign) + len(button_lines)))
        for u in missing:
            print("  MISSING in fragments of %s: %s" % (slug, u))
        for h in missing_h:
            print("  HEADING without a fragment in %s: %s" % (slug, h))
        for l in foreign:
            print("  NOT FROM THE SOURCE in %s: %s" % (slug, l))
        for b in button_lines:
            print("  BUTTON TEXT in a fragment of %s: %s" % (slug, b))

    extra = sorted(set(by_slug) - set(slugs))
    for slug in extra:
        problems += 1
        print("  PAGE WITHOUT A SOURCE FILE: %s (%d fragments)" % (slug, len(by_slug[slug])))

    print()
    print("pages: %d, source paragraphs and list items: %d, fragments: %d" % (len(slugs), total_units, len(fragments)))

    if html_dir:
        captions = []
        for slug in slugs:
            path = os.path.join(html_dir, slug + ".html")
            if not os.path.exists(path):
                problems += 1
                print("  NO PAGE CONTENT FILE: %s" % path)
                continue
            parser = Captions()
            parser.feed(open(path, encoding="utf-8").read())
            captions += [(slug, kind, text) for kind, text in parser.found]
        all_text = [norm(f["text"]) + " " + norm(f["section"]) for f in fragments]
        hits = 0
        for slug, kind, text in captions:
            inside = any(text in t for t in all_text)
            hits += inside
            print("photo %s on %s: \"%s\" -> %s" % (kind, slug, text, "INSIDE A FRAGMENT" if inside else "not in any fragment"))
        problems += hits
        print("photo captions and alt texts checked: %d, inside a fragment: %d" % (len(captions), hits))

    print("RESULT: %s" % ("ok" if problems == 0 else "%d problem(s)" % problems))
    sys.exit(0 if problems == 0 else 1)


if __name__ == "__main__":
    main()
