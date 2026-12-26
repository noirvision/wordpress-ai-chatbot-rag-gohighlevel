#!/usr/bin/env python3
"""Walks the site from the front page and requests every internal link it finds.

Usage:  check-links.py <site URL> [--ip=<address>]

--ip sends the requests for the site's host to that address (for a site that is
open only from the server itself: --ip=127.0.0.1).

Every <a href> of every page reached is requested once; pages of the site are
read in turn for more links. Stylesheets, scripts and images of those pages are
requested too. mailto: and tel: links are listed, not requested. Links to other
hosts are listed, not requested. Exit code 1 means some address did not answer
200 (after redirects).
"""
import socket
import sys
import urllib.error
import urllib.request
from html.parser import HTMLParser
from urllib.parse import urldefrag, urljoin, urlsplit


class Links(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.anchors, self.assets = [], []

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "a" and a.get("href"):
            self.anchors.append(a["href"])
        elif tag == "link" and a.get("href") and "stylesheet" in (a.get("rel") or ""):
            self.assets.append(a["href"])
        elif tag in ("script", "img") and a.get("src"):
            self.assets.append(a["src"])


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fetch(url, opener):
    """-> (status, final URL, content type, body); follows up to 5 redirects by hand."""
    chain = []
    for _ in range(6):
        try:
            with opener.open(urllib.request.Request(url, headers={"User-Agent": "check-links"}), timeout=30) as r:
                return r.status, url, r.headers.get("Content-Type", ""), r.read(), chain
        except urllib.error.HTTPError as e:
            if e.code in (301, 302, 303, 307, 308) and e.headers.get("Location"):
                chain.append(e.code)
                url = urljoin(url, e.headers["Location"])
                continue
            return e.code, url, "", b"", chain
    return 0, url, "", b"", chain


def main():
    args = [a for a in sys.argv[1:] if not a.startswith("--")]
    ip = next((a.split("=", 1)[1] for a in sys.argv[1:] if a.startswith("--ip=")), None)
    base = args[0].rstrip("/") + "/"
    host = urlsplit(base).hostname
    if ip:
        real = socket.getaddrinfo
        socket.getaddrinfo = lambda h, *a, **k: real(ip if h == host else h, *a, **k)
    opener = urllib.request.build_opener(NoRedirect)

    queue, seen = [base], {}  # url -> (status, final, kind, redirects)
    found_on, other, contacts = {}, set(), set()
    while queue:
        url = queue.pop(0)
        if url in seen:
            continue
        status, final, ctype, body, chain = fetch(url, opener)
        page = "text/html" in ctype and urlsplit(final).hostname == host
        seen[url] = (status, final, "page" if page else "file", chain)
        if not page or status != 200:
            continue
        parser = Links()
        parser.feed(body.decode("utf-8", "replace"))
        for kind, hrefs in (("a", parser.anchors), ("asset", parser.assets)):
            for href in hrefs:
                if href.startswith(("mailto:", "tel:")):
                    contacts.add(href)
                    continue
                target = urldefrag(urljoin(final, href))[0]
                if not urlsplit(target).path:
                    target = target.replace(host, host + "/", 1)
                if urlsplit(target).scheme not in ("http", "https"):
                    continue
                if urlsplit(target).hostname != host:
                    other.add(target)
                    continue
                found_on.setdefault(target, set()).add(urlsplit(url).path)
                if target not in seen and target not in queue:
                    # Only links (not assets) are read for more links: fetch() tells pages from files.
                    queue.append(target)

    bad = 0
    print("status  address  (found on N pages)")
    for url in sorted(seen):
        status, final, kind, chain = seen[url]
        note = " -> %s via %s" % (final.replace(base.rstrip("/"), ""), chain) if chain else ""
        print("%s  %s  %s%s  (%d)" % (status, kind, url.replace(base.rstrip("/"), "") or "/", note, len(found_on.get(url, ()))))
        if status != 200:
            bad += 1
            print("        linked from: %s" % ", ".join(sorted(found_on.get(url, ()))))
    print("mailto/tel links: %s" % (", ".join(sorted(contacts)) or "none"))
    print("links to other hosts: %s" % (", ".join(sorted(other)) or "none"))
    pages = sum(1 for v in seen.values() if v[2] == "page" and v[0] == 200)
    print("%d addresses requested, %d pages read, %d not 200" % (len(seen), pages, bad))
    sys.exit(1 if bad else 0)


if __name__ == "__main__":
    main()
