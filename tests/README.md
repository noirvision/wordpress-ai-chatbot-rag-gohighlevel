# Checks of the request queue and of the form rules

These checks run on the server, against the real plugin and the real database of
the site, but they send nothing to the CRM or to Slack. The folder is not a part
of the plugin: `scripts/deploy-plugin.sh` copies only `plugin/kestrel-assistant/`.

    KESTREL_SSH=user@host tests/run-on-server.sh queue-branches
    KESTREL_SSH=user@host tests/run-on-server.sh queue-two-runs
    KESTREL_SSH=user@host tests/run-on-server.sh form-rules

The wrapper copies the folder to a temporary place on the server, runs one check
as the site's system user and removes the copy. Each check refuses to start when
the table of requests holds requests that are not its own, and removes the
requests it stored, and only those.

The cron of the site sends stored requests to the real CRM once a minute. So a check
takes the lock of the queue before it stores anything and keeps it until its requests
are removed (`on-server/lock.sh`). When the lock is taken, the check stops with exit
code 75 and stores nothing. When a visitor sends a request in the middle of a check,
the check stops too and leaves that request to the cron. Do not start the PHP files
by hand.

| Check | What it shows |
|---|---|
| `queue-branches` | Every branch of the queue: success; a refusal repeated five times with pauses of 1, 2, 4 and 8 minutes, then "failed", one message about the failure and the Retry button; no answer to a note or to Slack ("unknown", never repeated); no answer to a contact or a deal (repeated, the search keeps them single); a run that died; a contact that already exists, with and without a deal; an urgent request; a request from the chat. The clock is a number passed to the queue, so the pauses take no real time. |
| `queue-two-runs` | Two runs of the queue at the same moment: without `flock` (the conditional UPDATE alone keeps every step single), under `flock` as the system cron starts it (the second run does not start), and two processes that take the same step at the same moment. |
| `form-rules` | Every rule of a submission, each with a request that breaks it: the token and its age, the trap field, the phone number, the ZIP code, the other fields, a repeated key. The requests go to the REST API through the web server. The queue is not run. |

## The stand-in

`stand-in/http-stand-in.php` is loaded into a WP-CLI process with `--require`.
From then on that process cannot reach any other host: every outgoing HTTP
request is answered by the stand-in, and a request to a host that is neither
the CRM nor Slack is refused. The CRM is played with a small state in a JSON
file, so a search after a creation finds what was created. Rules make it refuse,
drop the connection or carry a request out and then give no answer.

The stand-in writes the method and the path of each request to its log. Headers
and the address of the Slack webhook are never written.

## Substitutions for the scenarios

`scenarios/` holds small must-use plugins that are put on the server for one
check and removed right after it.

| File | What it does |
|---|---|
| `kestrel-wrong-model-key.php` | The answering model refuses the key, to see the reply given when the model is down |
| `kestrel-wrong-token.php` | The CRM refuses the token, to see the repeated attempts, the message in Slack and the Retry button |
| `kestrel-late-note.php` | The CRM gets the note, but its answer comes after the timeout, to see that the note is not sent twice |
| `kestrel-run-log.php` | Writes the time, method, path and status of every request to the CRM and Slack, without headers, bodies and ids |

## Replies of the final run

`results/set-a.csv` and `results/set-d.csv` hold every question of the two sets with the
type and the text of the reply, the sections found with their similarity, the tokens and
the time. In set D the rows with ids that begin with P are the earlier questions of a conversation.
The sets are run with `scripts/run-question-set.sh`.
