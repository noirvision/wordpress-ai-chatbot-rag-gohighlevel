# Building the site from the repository

The theme lives in `theme/kestrel-ridge/`. Pages are created by scripts, so the site can be rebuilt from this repository.

## Deploy the theme

    KESTREL_SSH=user@host scripts/deploy-theme.sh

## Build the pages

    KESTREL_SSH=user@host scripts/build-site.sh

The pages are listed in `site/pages.tsv`, one line per page: key, address, title, the pattern that holds the page, the schema.org type of the page (`FAQPage` or `-`), the `<title>` and the meta description. The wrapper copies `site/build-site.sh` and the list to the server and runs the script as the site's system user. The script activates the theme, imports the photos the patterns need from `theme/kestrel-ridge/assets/photos/` into the media library, writes the markup of each pattern into the content of its page, stores the title, the description and the schema.org type in the page's post meta and makes "Home" the front page. A second run changes nothing. `--prune` removes theme photos no page uses.

The theme prints the stored title and description, Open Graph tags and schema.org data itself (`theme/kestrel-ridge/inc/head.php`): `RoofingContractor` on every page, `FAQPage` on the page marked with it, built from the headings and paragraphs of that page. WordPress prints the canonical link.

Patterns never contain attachment IDs or uploads paths: they ask the theme for a photo by file name (`kestrel_ridge_photo()` in `functions.php`), and the script writes the rendered markup, with the real ID and URL, into the page.

## Check the page text against its source

    ssh user@host "curl -s --resolve <site-host>:443:127.0.0.1 https://<site-host>/" | python3 site/check-page-text.py path/to/page.md

The script takes the text inside `<main>`, leaves out photo captions, and compares it block by block with the Markdown source: headings with their levels, paragraphs, bulleted and numbered list items, links with their addresses and bold spans. It exits with 1 on any difference.
A straight apostrophe of the source that WordPress shows as a typographic one is accepted and counted in the summary line.

## Check the links

    ssh user@host "python3 - https://<site-host> --ip=127.0.0.1" < site/check-links.py

Walks the site from the front page, requests every internal link, stylesheet, script and image once and lists the answers. It exits with 1 when an address does not answer 200.

## Check titles, descriptions and schema.org data

    python3 site/check-head.py https://<site-host> [--ip=<address>] < site/pages.tsv

Run it where the site answers (on the server: copy the script and the list there, `--ip=127.0.0.1`). For every page of the list it compares the title and the description with the list, checks the canonical link, the Open Graph tags, the single H1 and the schema.org types, and prints a table and the schema.org data. It exits with 1 on any difference.
