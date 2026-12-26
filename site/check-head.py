#!/usr/bin/env python3
"""Compares the <head> of every page with the list of pages (site/pages.tsv).

Usage:  check-head.py <site URL> [--ip=<address>] < pages.tsv

For each page: the title and the description must equal the ones in the list;
the canonical link and og:url must be the page's own address; og:type, og:title,
og:description and og:image must be there; the page must have one H1 and
schema.org data of the type RoofingContractor (and the type named in the list).
Prints a table and the schema.org data found. Exit code 1 means a difference.
"""
import json
import re
import socket
import sys
import urllib.request
from html.parser import HTMLParser
from urllib.parse import urlsplit


class Head(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.title, self.meta, self.canonical, self.h1, self.ld = None, {}, [], 0, []
        self._in = None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "title" and self.title is None:
            self._in, self.title = "title", ""
        elif tag == "meta" and (a.get("name") or a.get("property")):
            self.meta.setdefault(a.get("name") or a.get("property"), []).append(a.get("content", ""))
        elif tag == "link" and a.get("rel") == "canonical":
            self.canonical.append(a.get("href", ""))
        elif tag == "h1":
            self.h1 += 1
        elif tag == "script" and a.get("type") == "application/ld+json":
            self._in = "ld"
            self.ld.append("")

    def handle_endtag(self, tag):
        if tag in ("title", "script"):
            self._in = None

    def handle_data(self, data):
        if self._in == "title":
            self.title += data
        elif self._in == "ld":
            self.ld[-1] += data


def main():
    args = [a for a in sys.argv[1:] if not a.startswith("--")]
    ip = next((a.split("=", 1)[1] for a in sys.argv[1:] if a.startswith("--ip=")), None)
    base = args[0].rstrip("/")
    host = urlsplit(base).hostname
    if ip:
        real = socket.getaddrinfo
        socket.getaddrinfo = lambda h, *a, **k: real(ip if h == host else h, *a, **k)

    errors, shown = [], set()
    print("| page | title | description | canonical | og | H1 | schema.org |")
    print("|---|---|---|---|---|---|---|")
    for line in sys.stdin.read().splitlines():
        if not line.strip() or line.startswith("#"):
            continue
        key, slug, _title, _pattern, schema, want_title, want_description = line.split("\t")
        path = "/" if key == "home" else "/%s/" % slug
        url = base + path
        with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "check-head"}), timeout=30) as r:
            page = Head()
            page.feed(r.read().decode("utf-8", "replace"))
        one = lambda name: page.meta.get(name, [None])[0] if len(page.meta.get(name, [])) == 1 else None
        types = []
        for raw in page.ld:
            try:
                data = json.loads(raw)
            except ValueError as e:
                errors.append("%s: schema.org data is not valid JSON: %s" % (path, e))
                continue
            types.append(data.get("@type"))
            text = json.dumps(data, ensure_ascii=False, indent=1)
            if data.get("@type") == "FAQPage":
                answers = data.get("mainEntity", [])
                print_later.append("%s FAQPage: %d questions\n%s" % (path, len(answers), text))
            elif text not in shown:
                shown.add(text)
                print_later.append("%s %s (the same on every page unless shown again)\n%s" % (path, data.get("@type"), text))
        checks = [
            ("title", page.title, want_title),
            ("description", one("description"), want_description),
            ("canonical", page.canonical[0] if len(page.canonical) == 1 else page.canonical, url),
            ("og:url", one("og:url"), url),
            ("og:title", one("og:title"), want_title),
            ("og:description", one("og:description"), want_description),
            ("og:type", one("og:type"), "website"),
            ("H1 count", page.h1, 1),
            ("schema.org types", types, ["RoofingContractor"] + ([schema] if schema != "-" else [])),
        ]
        for name, got, want in checks:
            if got != want:
                errors.append("%s: %s is %r, expected %r" % (path, name, got, want))
        image = one("og:image")
        if not image or not re.match(r"https?://", image):
            errors.append("%s: og:image is %r" % (path, image))
        og = "type %s; image %s" % (one("og:type"), (image or "").replace(base, ""))
        print("| %s | %s | %s | %s | %s | %d | %s |" % (
            path, (page.title or "").replace("|", "\\|"), one("description"),
            (page.canonical[0] if page.canonical else "").replace(base, ""), og, page.h1, ", ".join(map(str, types))))

    print()
    print("\n\n".join(print_later))
    print()
    if errors:
        print("DIFFERENCES: %d" % len(errors))
        print("\n".join(errors))
        sys.exit(1)
    print("OK: titles, descriptions, canonical links, Open Graph tags, H1 and schema.org types match the list")


print_later = []

if __name__ == "__main__":
    main()
