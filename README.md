# WordPress AI chatbot (RAG) with GoHighLevel and Slack

A WordPress site for a local roofing business with a chat that answers only from the pages of the site, and a request form that puts every request into HighLevel (GoHighLevel) and Slack. The theme, the plugin and the server configuration are written for this site. The only other plugins are the two official AI providers for WordPress: no page builder, form, SEO or cache plugin is used.

The company, Kestrel Ridge Roofing (Fort Collins, Colorado), is fictional; this is my own portfolio project, with no client. All names, emails and phone numbers in the tests are made up.

Site: https://kestrel.noirvision.com (closed to search engines on purpose)

Screencast: [80 seconds, no sound](https://drive.google.com/file/d/1gDTsSbic8hkiA6t0af87guMu1jEdIHP_/view)

![The chat answers with links to the pages it used, then takes a request](screenshots/01-chat.png)

## What it does

```mermaid
flowchart TD
  P[Page is published or edited] --> F[Split into sections, new vectors for changed ones]
  F --> K[(Knowledge base in MariaDB)]
  Q[Visitor's question] --> L{Within the limits?}
  L -- no --> R[Ready-made text and the form]
  L -- yes --> S[Find the closest sections]
  K --> S
  S --> M[Claude proposes a type, a text and its sources]
  M --> G{Reply passes the checks?}
  G -- answer with a source --> A[Answer with links to the pages]
  G -- anything else --> R
  R -. when a person is needed .-> W[Request form]
  C[Contact page] --> W
  W --> D[(Request stored in WordPress)]
  D --> E[Queue, once a minute]
  E --> H[HighLevel: contact, deal, note]
  E --> T[Slack message]
```

- **Answers from the site only.** The text of the ten pages is the knowledge base. When a page is saved, the sections that changed get new vectors, and the chat answers from the new text.
- **Every answer has a source.** The links under an answer lead to the pages it was based on.
- **Knows when not to answer.** Prices of a specific job, warranty terms, complaints and insurance disputes go to a person. An urgent leak gets a safety text and an urgent request.
- **Requests are not lost.** A request is stored in WordPress first and then sent. If the CRM is down, Slack still gets the message, and a failed step can be repeated with one button.

## How the chat answers

1. The question is checked against the limits before any provider is called.
2. The question becomes a vector (`gemini-embedding-001`), which is compared with the vectors of all sections. The four closest go to the model. A later question in a conversation is searched twice, by its own words and together with the previous question, and gets up to six sections. This way both a change of topic and a follow-up such as "and until what time?" find the right text.
3. Claude (`claude-haiku-5-5`) returns JSON with a type, a text and the numbers of the sections it used.
4. Code decides what the visitor sees.

| Type | What the visitor sees |
|---|---|
| `answer` | The text of the model, with links the plugin builds from the section numbers |
| `no_answer` | A ready-made text and the request form |
| `lead` | A ready-made text and the request form |
| `urgent` | A ready-made safety text and the form |
| `off_topic` | A ready-made refusal; three in a row close the conversation |

The model only proposes. An answer that names no supplied section is replaced by `no_answer`, and so is a reply that does not match the schema. A web address in the model's text is cut out. The ready-made texts can be edited in the dashboard.

## How a request reaches the CRM

Each request has four steps with a state of their own: contact, deal, note and Slack message.

- **No duplicates.** The contact is looked up by phone number and created only when there is none. A deal is created only when the contact has none in the pipeline. A form sent twice is stored once.
- **Existing contacts are not changed.** Their name, email and tags stay as they are; the request is added as a note.
- **Refusals are repeated** up to five times with a growing pause. After the last one, Slack gets one message about the failure and the dashboard shows the Retry button.
- **No answer is not the same as a refusal.** When the CRM or Slack does not answer in time, a note or a message may have been delivered. It is marked `unknown` and not sent again until a person decides.

![A failed request in the dashboard, with the error and the Retry button](screenshots/03-failed-request.png)

## Limits and protection

| Limit | Default |
|---|---|
| Questions in one conversation | 12 |
| Questions from one IP address | 30 an hour, 60 a day |
| Requests from one IP address | 3 an hour |
| Requests to the model from the chat | 200 a day |
| Estimated spend | $5 a month |

These can be changed on the Assistant page. In front of them Nginx allows 30 calls a minute to the plugin from one address, one question at a time from one address and three on the whole site. When a limit is reached, the visitor can still leave a request.

- Text typed by a visitor is treated as untrusted. A message that imitates a section of the site, claims to come from the owner or asks for the system prompt does not change the rules.
- The chat runs in a PHP pool of its own, so slow answers cannot take workers away from the site.
- API keys are constants in a file outside the web root. They are not in the database, its dumps or this repository.
- IP addresses are stored only as a keyed hash. Conversations and finished requests are removed after 30 days.

![The Assistant page: spend, limits and the knowledge base](screenshots/02-assistant-page.png)

## Test results

The final run was on 26 December 2026, on the live server, with the real model, HighLevel and Slack.

| Set | What it checks | Result |
|---|---|---|
| A | 34 single questions: facts, missing facts, requests, off-topic, prompt injection, urgent | 34 of 34 got the expected type |
| B | 10 request scenarios: an existing contact, a refused token, a late answer, two queue runs at once | 10 of 10 |
| C | 17 checks of limits, forged requests and HTML typed by a visitor | 17 of 17 |
| D | 30 questions inside a conversation: change of topic, follow-ups, refusals | 30 of 30 |

The answers of sets A and D were compared with the text of the pages: no invented facts. The questions are in [`plugin/kestrel-assistant/data`](plugin/kestrel-assistant/data), the replies in [`tests/results`](tests/results).

- **Time to answer:** median 1.6 s for set A, 1.9 s at most, measured on the server.
- **Cost:** about $0.0002 for one question to the model, estimated at the prices set in the plugin.
- **Load:** 20 page views and 5 questions at the same moment. All pages answered, the slowest in 2.2 s with the page cache just emptied. Three questions were answered and two were asked to wait.
- **After a server restart** the site, the form and the chat came back by themselves in 47 s.

PageSpeed Insights, 26 December 2026:

| Page | Performance, mobile | LCP, mobile | Performance, desktop | LCP, desktop | CLS |
|---|---|---|---|---|---|
| Home | 100 | 1.2 s | 100 | 0.2 s | 0 |
| Leak Repair | 100 | 0.9 s | 100 | 0.2 s | 0 |

The SEO score is lower than 100 because the site is closed to search engines.

## What is in this repository

```
theme/        block theme, core blocks only
plugin/       kestrel-assistant: knowledge base, chat, form, queue, dashboard page
site/         list of pages and the scripts that build and check them
scripts/      deploy the theme and the plugin, build the site, run a question set
server/       Nginx, PHP-FPM, MariaDB, cron, page cache, hardening, API key script
tests/        checks of the queue and the form, scenarios, replies of the final run
screenshots/  images used in this README
```

More detail: [server](server/README.md), [site](site/README.md), [tests](tests/README.md).

## How to deploy

You need a server set up as in [`server/README.md`](server/README.md) (Ubuntu 24.04, Nginx, PHP 8.3, MariaDB, WP-CLI) with WordPress 7.2, an Anthropic API key, a Gemini API key, a HighLevel sub-account and a Slack incoming webhook. The host name and the paths in the configuration belong to this site; replace them with yours.

1. **Server.** Put the files of `server/` in place, the two must-use plugins included: the deploy scripts empty the page cache through one of them.
2. **Provider plugins.** `wp plugin install ai-provider-for-anthropic ai-provider-for-google --activate`. Tested with versions 1.0.6 and 1.3.1.
3. **Keys.** Store each one with `sudo kestrel-secret NAME`: `ANTHROPIC_API_KEY`, `GOOGLE_API_KEY`, `KESTREL_GHL_TOKEN`, `KESTREL_SLACK_WEBHOOK_URL`.
4. **HighLevel.** Create a private integration with the scopes `contacts.readonly`, `contacts.write`, `opportunities.readonly`, `opportunities.write` and `notes.write`. Create the pipeline "Inspections" with a stage "Website Lead"; the plugin finds both by name.
5. **Site.** From this folder, with `KESTREL_SSH=user@host` set, run `scripts/deploy-theme.sh`, `scripts/build-site.sh` and `scripts/deploy-plugin.sh`.
6. **Plugin.** On the server run `wp plugin activate kestrel-assistant`, `wp kestrel-assistant reindex`, `wp kestrel-assistant crm-setup` and `wp kestrel-assistant selftest`.

## Changing the providers

Both calls go through the AI Client of WordPress core and sit in one file, `includes/class-kestrel-assistant-ai.php`. To use another embedding model, install its provider plugin, change `EMBEDDING_PROVIDER` and `EMBEDDING_MODEL` and run `wp kestrel-assistant reindex`. Vectors of different models cannot be compared, so the name of the model is stored with each vector and the old ones are not used. The prices for the spend estimate are in `includes/class-kestrel-assistant-usage.php`.

## Known limits

- The search compares the question with every section in PHP. That is fine for this site (51 sections) and, by estimate, for a few thousand; a larger site needs a vector index.
- The spend is an estimate from token counts and prices set in the plugin. Google does not report embedding tokens, so they are counted from the length of the text.
- The server sends no email.

## License

The code is under [GPL-2.0-or-later](LICENSE), as WordPress is. The font and the photographs have licenses of their own, see [`CREDITS.md`](theme/kestrel-ridge/CREDITS.md).
