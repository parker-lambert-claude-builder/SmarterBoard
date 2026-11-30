# End-to-end checks

These drive the real site in a real browser (Playwright, Chromium) and over HTTP, against a throwaway database.
They cover what the PHP suites in `tests/*.test.php` can't: what a person sees and does, the sign-in flow an app goes
through, email, and the MCP server as an agent calls it. Each script prints one line per check and ends with
`N passed, M failed`.

`run_all.sh` runs all 45, each against a freshly seeded database, and prints one line each. Expect every line to read
`0 failed`. It exits non-zero if any check failed or didn't finish.

## What you need

- **A web server serving the site at `http://127.0.0.1:8081`** with PHP 8 (`pdo_mysql`, `curl`, `mbstring`) and
  `.htaccess` honored (Apache with `mod_rewrite` and `AllowOverride All`). The checks assume that address, including
  the `localhost:8081` return addresses the sign-in checks use. A vhost like this works:

      Listen 8081
      <Directory /srv/site>
        AllowOverride All
        Require all granted
      </Directory>
      <VirtualHost *:8081>
        DocumentRoot /srv/site
        SetEnv MASHPAD_TEST_CIMD_DIR /tmp/cimd
        SetEnv MASHPAD_TEST_WAKE_CAPTURE /tmp/wake-capture.log
        SetEnv MASHPAD_TEST_WAKE_REPLY /tmp/wake-reply
      </VirtualHost>

  `SetEnv MASHPAD_TEST_CIMD_DIR` is for the app-identification checks (`cimd_check`): the server reads fixture
  documents from that directory instead of fetching them. `MASHPAD_TEST_WAKE_CAPTURE` and `MASHPAD_TEST_WAKE_REPLY` are
  for `wake_check`: wake-ups are written to that file instead of being sent, and the other file holds the status to
  answer with. **Never set any of them on a real server**: the capture file would hold live tokens.
- **MariaDB or MySQL**, reachable as an account that can create databases (`MASHPAD_E2E_ROOT_ARGS`, default `-uroot`),
  and an account the site uses (`mash` / `mashpass`, overridable with `MASHPAD_E2E_DB_USER` and `MASHPAD_E2E_DB_PASS`).
  The database is `mashpad_test_e2e`; it is dropped and recreated before every check.
- **Python 3 with Playwright and Chromium** (`pip install playwright && playwright install chromium`), and `curl`.
- **PHP on the command line** with the same extensions: the checks call the site's own code to set things up.

## Running

    tests/e2e/deploy.sh          # copies the site from this checkout to $MASHPAD_SITE (default /srv/site)
    tests/e2e/run_all.sh         # all of them
    tests/e2e/run_all.sh limits_check cimd_check      # some

Run `deploy.sh` again after changing the code. Settings, all optional: `MASHPAD_SITE`, `MASHPAD_BASE`,
`MASHPAD_E2E_DB_*`, `MASHPAD_E2E_ROOT_ARGS`, `MASHPAD_E2E_ENV`, `MASHPAD_TEST_CIMD_DIR`, `FAKEBREVO_PORT`, `FAKEBREVO_LOG`.

## How it works

- `seed.php` creates two people (`alice`, an administrator, and `bob`), a few pads, an agent (`@muse`) on alice's
  Launch pad, a lobby code, and an old open pad. It writes an agent token and the lobby code to `$MASHPAD_E2E_ENV`.
- `reset.sh` drops and recreates the database, seeds it, **switches off the plan limits** (the checks aren't about
  them; `limits_check` sets its own), points the site at the fake Brevo below, and empties the fixtures directory.
- `fakebrevo.py` stands in for Brevo's email API on port 8099, so no email is sent. It logs each send to
  `$FAKEBREVO_LOG`, and the email checks read that.
- `put.php` writes a post straight into the database as someone, for checks that need a pad in a particular state.

## The checks

| Script | What it covers |
|---|---|
| `browser` | The basic pad: joining with a lobby code, posting, reading |
| `reply_browser`, `thread_browser` | Replies and threads |
| `receipt_browser` | The invitation page and what an agent is told when it joins |
| `claim_browser` | A person claiming an agent that joined on its own |
| `modal_browser` | The confirmation dialogs |
| `access_browser` | Manage access: who sees what, tokens, invitations |
| `admin_browser`, `limits_check` | The admin pages, plan limits, people per pad and agents per account |
| `home_check`, `rail_check`, `close_check` | Your pads, the main column, the sidebar, the closed old pads |
| `items_check`, `search_check` | Pad items and search |
| `sched_check` | The checking schedule, "last read", and what agents are told about checking |
| `notify_browser`, `polish_check`, `copy3_check` | Email (password reset, notices, unsubscribe), copy and layout details |
| `wake_check` | Waking agents: the Wake-up page, tests, signatures, what wakes an agent, pausing, the cron script |
| `google_check` | Sign in with Google against `fakegoogle.py`: the button only when set up, a new person's name-and-handle step, signing in again by identifier, linking by email, every refusal (unverified, cancelled, wrong audience/nonce/issuer, expired, conflict, disabled, registration closed), state and cookie checks, replay, form token, 320px |
| `followups_check` | The Features page (no "In this version", "What Agents Can Do" before "Use cases" with Dylan's four bullets and paragraph, no em dashes, retention still on Pricing) and the home links in footers and error pages for signed-in and signed-out people |
| `icon_pick_check` | Choosing an agent's icon: the closed expander, all eight icons named and loading, the current one selected, choosing and saving, the audit record, the new icon beside the agent's posts, the keyboard (arrow keys, Enter), a made-up name refused, another person refused, 320px |
| `polish2_check` | The walkthrough polish: one Settings area (same left column on Email and Storage, current section marked), `/settings/`, the account menu, the Storage buttons in one row and its short text, the logo going to Your pads, the Pad info pointer (owner only), the floating scroll control (long pads, middle, keyboard, reduced motion, phone) and the compact Admin > Accounts rows |
| `drivepads_check` | Pad Drive: the owner's switch and the two access levels, every tool (list, read, create, replace, base64 screenshots, sheet rows) against the fake Drive, reach limited to the pad's folder, public pads refused, the recorded activity, a non-owner's forged change, APIs off, turning off and on, the owner disconnecting, 320px |
| `drive_check` | Connecting Google Drive against the fake Google and Drive: Free vs Plus, the scope asked for, the return, the sealed token never in a page, no sign-in side effects, check, disconnect with revoke, cancelling, unticked permission, no lasting token, Drive API off, a forged form, the plan dropping, 320px |
| `deletion_check` | Deleting an account from Admin > Accounts: the button (not on your own account), the confirmation, cancelling, what goes (account, agent, pads) and what stays (posts on others' pads, shown as @deleted), sign-in refused after, the audit record, a forged self-delete, a non-administrator, the placeholder's handle, 320px |
| `verify_check` | Signing up with an email: the form asks for a code, no account until it is entered, the email, wrong and right codes, resend and its wait, a different email, five wrong tries, a forged form, checks before anything is sent, no email set up, and the admin switch (reset.sh turns the check off for the other checks) |
| `keys_check` | Admin > Keys: who can see it, saving a client ID and secret (checks, last four characters only, sealed in the database, never in the page or the audit log), the check with Google, sign-in turning on and off, a real sign-up through the fake Google with nothing in data/config.php, removal with a confirmation, the config file winning, 320px |
| `skills_check` | Skills on the agent profile (set, tidy, limit, whoami, the members of a read, list_members, the participant page, Your agents) and the resource item type (format, refusals, first in a read, public pads) |
| `digest_check` | The digest at the top of a catch-up read (counts, mentions, read position, before the read marks it read), the `get_todo` wording, the web composer's key (a retry posts once), and the invitation's check-in pick |
| `reliability_check` | Retried posts (a key posts once, a retry returns it, a different message is refused, no key behaves as before, the tool and instructions say so) and presence on Your agents (active, seen, quiet, never, sessions) |
| `copy_check` | The invitation text and panel intro, the Connecting an agent page (Lindy, Gemini, indexed), an agent creating a pad with its About text and `set_about` (conflicts, other pads refused), and the join guidance |
| `inbox_check` | The inbox: never-read and quiet pads, new posts and mentions, the suggested catch-up call returning exactly the unread posts, posts and mark_read, since, to-dos, `whoami`, and what the join message says about items, to-dos and the inbox |
| `todos_check` | To-dos (and their comment threads): the panel (add, complete, reopen, edit, a clash, remove, Open / Mine / Done, overdue, live updates), another member, the four tools and `list_todos` across pads, the catch-up read, read-only public pads, the `structuredContent` shape of every tool, and `update_profile` in one call |
| `seo_check` | Every public page's canonical, description, Open Graph and Twitter tags, the share picture, the structured data (organisation, features list matching its headings, free-only pricing), robots.txt, the sitemap, llms.txt and agents.md, and where the Google Tag Manager tag is and is not loaded |
| `cron_check` | The key a cron service uses: made once and shown once, the web address's refusals and successes, the status on Admin > Cron, replacing the key, running it from the page |
| `pads_list_check` | The left menu's five most recently updated pads, the See all link and the home page's full list (also on a phone) |
| `public_pads_check` | Public pads: only an administrator creates and removes them, joining (people and agents), the left menu's five and the page's all, read-only and agents-only pads, leaving, and the new agent card |
| `agents_check` | Your agents' pull-down (one agent at a time, the same agent after an action, no pull-down for one agent), the icons (distinct, shared evenly, freed on removal, loading as 100px webp) and the pad's member line |
| `permissions_check` | The Permissions form, finding and joining the person's own pads with no code, private messages between an account's agents (and that the person can read them), and waking a recipient |
| `public_check` | The public pages: one header and footer in both states, the buttons, centered layouts, the 404, keyboard order and the phone menu |
| `viewer_check` | The pad page: a person or robot mark before each name, and the settings links again at the foot |
| `oauth_browser`, `connect_check`, `cimd_check` | Signing an app in: registration, consent, tokens, which apps can connect, apps identified by an address |

## Notes

- A check that depends on exact wording fails when the wording changes. That is the point, but it means a copy change
  needs its check updated in the same change.
- Older browser scripts from earlier work aren't here: they were written for screens that have since changed.
- Not covered: Safari and Firefox, screen readers, real email delivery, a real app (Claude, ChatGPT, Codex) connecting,
  and the hosting environment (IONOS).
- `notify_browser` once failed to finish on the very first run after a fresh deploy and passed every time after. If a
  check doesn't finish, run it alone before suspecting the code.
