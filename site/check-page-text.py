#!/usr/bin/env python3
"""Compares the text of a published page with its Markdown source.

Usage:  check-page-text.py <source.md> < page.html

Only the content of <main> is compared, so the header and the footer are left
out. A link that stands alone (a button) counts as a paragraph. Photo captions
(<figcaption>) are skipped: they describe the photo and are not part of the
source text. Everything else must match the source exactly: the order and the
text of headings (with their level), paragraphs and list items (bulleted "li",
numbered "oli"), every link with its address and every bold span. Exit code 1
means a difference.

One difference is accepted and counted: WordPress shows a straight apostrophe
or quote of the source as a typographic one. The count is in the summary line.
"""
import re
import sys
from html.parser import HTMLParser

BLOCKS = {"h1", "h2", "h3", "h4", "h5", "h6", "p", "li"}
SKIP = {"figcaption", "script", "style", "noscript", "template"}


class Page(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.in_main = 0
        self.skip = 0
        self.block = None
        self.kind = None
        self.text = []
        self.blocks = []  # (kind, text)
        self.links = []  # (text, href)
        self.link = None
        self.strong = []  # text of every <strong>
        self.bold = None
        self.lists = []  # open <ul>/<ol>, innermost last
        self.stray = []

    def handle_starttag(self, tag, attrs):
        if tag == "main":
            self.in_main += 1
            return
        if not self.in_main:
            return
        if tag in SKIP:
            self.skip += 1
        if self.skip:
            return
        if tag in ("ul", "ol"):
            self.lists.append(tag)
        elif tag in BLOCKS and self.block is None:
            self.block, self.text = tag, []
            if tag == "li" and self.lists and self.lists[-1] == "ol":
                self.kind = "oli"
            else:
                self.kind = tag
        elif tag in ("strong", "b"):
            self.bold = []
        elif tag == "a":
            self.link = [dict(attrs).get("href", ""), []]
            if self.block is None:
                # A link on its own (a button) is a paragraph of its own in the source.
                self.block, self.text = "a", []
        elif tag == "br" and self.block:
            self.text.append(" ")

    def handle_endtag(self, tag):
        if tag == "main":
            self.in_main -= 1
            return
        if not self.in_main:
            return
        if tag in SKIP:
            self.skip -= 1
            return
        if self.skip:
            return
        if tag in ("ul", "ol"):
            if self.lists:
                self.lists.pop()
        elif tag in ("strong", "b") and self.bold is not None:
            self.strong.append(norm("".join(self.bold)))
            self.bold = None
        elif tag == "a" and self.link:
            self.links.append((norm("".join(self.link[1])), self.link[0]))
            self.link = None
            if self.block == "a":
                self.blocks.append(("p", norm("".join(self.text))))
                self.block = None
        elif tag == self.block:
            self.blocks.append((self.kind, norm("".join(self.text))))
            self.block = None

    def handle_data(self, data):
        if not self.in_main or self.skip:
            return
        if self.link is not None:
            self.link[1].append(data)
        if self.bold is not None:
            self.bold.append(data)
        if self.block:
            self.text.append(data)
        elif data.strip():
            self.stray.append(norm(data))


def norm(s):
    return re.sub(r"\s+", " ", s.replace("\u00a0", " ")).strip()


CURLY = str.maketrans({"\u2018": "'", "\u2019": "'", "\u201c": '"', "\u201d": '"'})


def same(want, got, curly):
    """True when the page has the source text; typographic quotes are counted in curly."""
    if want == got:
        return True
    if want is None or got is None or want[0] != got[0] or want[1] != got[1].translate(CURLY):
        return False
    curly.append(sum(1 for a, b in zip(want[1], got[1]) if a != b))
    return True


LINK = re.compile(r"\[([^\]]+)\]\(([^)]+)\)")
BOLD = re.compile(r"\*\*(.+?)\*\*")
STEP = re.compile(r"\d+\. +")


def source(md):
    blocks, links, strong = [], [], []
    for part in re.split(r"\n\s*\n", md.strip()):
        lines = [l for l in part.split("\n") if l.strip()]
        if all(l.lstrip().startswith("- ") for l in lines):
            items = [("li", l.lstrip()[2:]) for l in lines]
        elif all(STEP.match(l.lstrip()) for l in lines):
            items = [("oli", STEP.sub("", l.lstrip(), count=1)) for l in lines]
        else:
            m = re.match(r"(#{1,6}) +(.*)", lines[0])
            if m and len(lines) == 1:
                items = [("h%d" % len(m.group(1)), m.group(2))]
            else:
                items = [("p", " ".join(lines))]
        for kind, text in items:
            links += [(norm(BOLD.sub(r"\1", t)), h) for t, h in LINK.findall(text)]
            text = LINK.sub(r"\1", text)
            strong += [norm(t) for t in BOLD.findall(text)]
            blocks.append((kind, norm(BOLD.sub(r"\1", text))))
    return blocks, links, strong


def main():
    want_blocks, want_links, want_strong = source(open(sys.argv[1], encoding="utf-8").read())
    page = Page()
    page.feed(sys.stdin.read())
    got_blocks = [b for b in page.blocks if b[1]]
    site = re.compile(r"^https?://[^/]+")
    got_links = [(t, site.sub("", h)) for t, h in page.links]
    errors, curly = [], []

    for i in range(max(len(want_blocks), len(got_blocks))):
        w = want_blocks[i] if i < len(want_blocks) else None
        g = got_blocks[i] if i < len(got_blocks) else None
        if not same(w, g, curly):
            errors.append("block %d:\n  source: %r\n  page:   %r" % (i + 1, w, g))
    for i in range(max(len(want_links), len(got_links))):
        w = want_links[i] if i < len(want_links) else None
        g = got_links[i] if i < len(got_links) else None
        if not same(w, g, []):
            errors.append("link %d:\n  source: %r\n  page:   %r" % (i + 1, w, g))
    for i in range(max(len(want_strong), len(page.strong))):
        w = want_strong[i] if i < len(want_strong) else None
        g = page.strong[i] if i < len(page.strong) else None
        if not same(("b", w) if w is not None else None, ("b", g) if g is not None else None, []):
            errors.append("bold %d:\n  source: %r\n  page:   %r" % (i + 1, w, g))
    if page.stray:
        errors.append("text outside headings, paragraphs and list items: %r" % page.stray)
    h1 = sum(1 for k, _ in got_blocks if k == "h1")
    if h1 != 1:
        errors.append("the page has %d H1 headings, expected 1" % h1)

    print("source: %d blocks, %d links, %d bold; page: %d blocks, %d links, %d bold; H1: %d; H2: %d; typographic quotes: %d"
          % (len(want_blocks), len(want_links), len(want_strong), len(got_blocks), len(got_links),
             len(page.strong), h1, sum(1 for k, _ in got_blocks if k == "h2"), sum(curly)))
    if errors:
        print("DIFFERENCES: %d" % len(errors))
        print("\n".join(errors))
        sys.exit(1)
    print("OK: the page text matches the source")


if __name__ == "__main__":
    main()
