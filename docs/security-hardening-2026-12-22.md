# Hardening of the website, 2026-12-22

Scope: PHP backend, Angular frontend, OVH package, GitHub workflows. Two independent read-only audits
produced the findings; each fix started with a failing test and went through a second review.

## Fixed

| Finding | Fix |
| --- | --- |
| Slim 4.15 parses XML bodies of anonymous requests and is open to entity expansion (denial of service); advisories for slim/psr7 and phpdotenv | Slim 4.16.3, slim/psr7 1.9.0, phpdotenv 5.8.1 |
| Anyone knowing an e-mail could keep that account locked with 5 wrong passwords per 15 minutes | limit of 5 per e-mail + IP, 60 per IP, 50 per e-mail in total |
| Parallel logins passed the limit; response time revealed existing accounts | attempt reserved before the password check; always one hash comparison |
| Login or refresh racing a password change kept a valid session | user and session re-read before tokens are issued |
| Two people editing one post or content item: the later save deleted the other's photos | integer `version`, conditional update, 409 `EDIT_CONFLICT` before any file is deleted |
| Saving a post before it loaded wiped its text and photos | no form until loaded |
| Failed logout looked successful, the session stayed on a shared computer | the panel stays open with an error; only 401/204 count as logged out |
| Text or uploads lost on Back, reload, Esc, or while a save was running | one shared unsaved-changes guard for all edit pages |
| Huge page numbers and invalid UTF-8 in addresses, duplicate titles saved at once, Atlas DNS outage gave a bare 500 | clamped or rejected input, retry with the next slug, lazy database client |
| A malformed `MONGO_URI` could be written to the error log with its password | redacted in both log paths |
| A typo in `APP_ENV` turned on error details and allowed `seed.php --fresh` | everything except `dev` and `test` counts as production |
| Phones: page scrolled sideways at 125/150% text, error messages cut off, iPhone zoom in small fields, banner did not resume after a tap | CSS and pointer handling |
| Footer link contrast below WCAG AA on every page | inherits the footer colour |
| Images with fixed names were cached for a year; `.ovhconfig` was publicly readable | a year only for hashed names, a day otherwise; dotfiles denied except `/.well-known` |
| Lost response to creating a post or content item: saving again created a second one | the form assigns the `id` and an attempt number; a later attempt updates the stored item, a late older one gets 409 (review finding: it would have undone the corrected text and deleted photos), and so does any attempt after someone else's edit |
| Unsaved choice of theme or decorations was dropped on leaving the page and after saving a theme in the dialog | covered by the same guard; reloading the list keeps the choice |
| Banner images exceeded the size budget (up to 376 kB) | 9 files recompressed to at most 120/180/250 kB for 768/1280/1920 px |
| `pr_agent.yml`: any GitHub user's comment started a job holding a secret; action followed a moving branch | maintainers' `/` comments on pull requests only, pinned SHA |

## Accepted

- `mongodb/mongodb` stays at 1.15 (the extension on OVH). Its two advisories concern GridFS and database
  names taken from input; the site uses neither.
- Quill's advisory concerns formats that the editor has disabled; the server sanitises HTML anyway.
- A distributed attack from at least 10 addresses can still lock one account for 15 minutes.
- The pinned pr-agent action still pulls a moving Docker image tag.

- `frontend/src/assets/images/start/*.png` are an older version of the banners (misspelled sign, cropped cross).
  The banners in use exist only as WebP, so `optimize-images.mjs` shrinks those in place and never uses the PNGs.

## Tests

The local MongoDB container needs a raised open file limit (`docker-compose.yml`), otherwise it aborts during
PHPUnit. Playwright can show a blank page with `ERR_NETWORK_CHANGED` when any Docker container on the machine
starts or stops during the run: this is Chromium reacting to the network interface, not the site.

Playwright uses its own port 4310 and refuses to reuse a running server: on 4300 it once tested another project's preview.

## Release

No data migration and no new settings. Upload the whole package as in `deploy.md`. Not checked here: the real
OVH server (`.user.ini`, `REMOTE_ADDR`) and real phones.
