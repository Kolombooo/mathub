# Connect Claude to MatHub: step by step

After this, you can tell Claude "grade the submissions for Algebra test 2". Claude reads the assignment and the anonymous submissions, shows you its grading in chat, and, once you agree, saves **draft** marks. You review and record them yourself in MatHub's marking screen.

Claude never sees student names or student records, and it cannot record a mark.

## What you need first

| Need | Why |
|---|---|
| MatHub running at a **public https address**, such as `https://mathub.example.com` | Claude's servers connect to MatHub from the internet. `localhost` and `http://` addresses do not work. |
| The version of MatHub that includes `/mcp` | Rebuild and redeploy the image (`docker compose up -d --build`). The build runs `composer install` and builds the dashboard. |
| A teacher password that is **not** `changeme` | You type this password to approve the connection. |
| A Claude plan that offers custom connectors (Settings → Connectors) | Plans and rollout differ. If you don't see "Add custom connector", use Option B below. |

If MatHub runs behind a reverse proxy (nginx, Caddy, Cloudflare Tunnel), tell MatHub its public address, so it advertises the right URLs. In `docker-compose.yml`, under the `mathub` service:

```yaml
    environment:
      MATHUB_PUBLIC_URL: https://mathub.example.com
```

Then run `docker compose up -d`.

## Step 1: Check that the server answers

Run this from any computer (replace the address):

```bash
curl -i -X POST https://mathub.example.com/mcp -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

You should see `HTTP/… 401` and a `WWW-Authenticate: Bearer resource_metadata="https://mathub.example.com/.well-known/oauth-protected-resource"` header. The 401 is correct: it means MatHub is waiting for a login. Also check that this opens in a browser and shows JSON:

`https://mathub.example.com/.well-known/oauth-authorization-server`

If the address inside is `http://…` or the wrong host, set `MATHUB_PUBLIC_URL` (above).

## Option A: claude.ai (recommended)

1. Open claude.ai → **Settings → Connectors → Add custom connector**.
2. **Name:** `MatHub`. **URL:** `https://mathub.example.com/mcp`. Leave any "advanced" client ID or secret fields empty: Claude registers itself. Click **Add**.
3. Click **Connect** on the new MatHub entry. A MatHub page opens: *"Connect Claude to MatHub?"*
4. Check that the page says it will return you to `claude.ai`. Enter your **teacher username and password** and press **Approve**.
5. You return to Claude and MatHub shows as connected.
6. In a new chat, open the tools menu (the **+** or sliders icon near the message box) and make sure **MatHub** is switched on.

Approving does not log you in to MatHub and does not unlock student records. It only lets Claude use the grading tools.

## Option B: Claude Code or the API (token instead of the browser)

In MatHub open **Settings → Claude connections → Create access token**, name it, and copy the token (`mhk_…`). It is shown **once**. (From a terminal: `docker compose exec mathub php tools/mcp-token.php create "Claude Code"`.) Then, on your computer:

```bash
claude mcp add --transport http mathub https://mathub.example.com/mcp --header "Authorization: Bearer mhk_PASTE_TOKEN_HERE"
```

## Step 2: Try it

Start with something that cannot do harm:

> List my MatHub assignments and tell me how many submissions are waiting to be marked.

Then grade:

> Grade the waiting submissions for "Algebra test 2". Show me a table with each answer, the points you would give, and a one-line reason. Don't save anything yet.

Claude shows its grading in chat. Change what you disagree with ("give Q3 full marks"). When you are happy:

> Looks good, stage these marks.

Claude saves drafts. **Nothing is recorded yet.**

## Step 3: Review and record in MatHub

1. Open `/newadmin` → the exam → **Results** → open a submission (or use the marking queue).
2. Submissions with drafts show a purple **Claude draft** tag in the queue.
3. A banner says *"Claude suggested marks for this student"*. Under each answer you see Claude's points and reason.
4. Click **Load into marks**, adjust anything, then press **Save, mark and go to next**. Only now are the marks recorded. Use **Discard** to throw a draft away.

Claude sees students only as random ids. You see the names in MatHub.

## Seeing and removing access

In MatHub open **Settings → Claude connections**. It shows the address to paste into Claude, every connector and token with when it was connected and last used, and a **Remove** button for each. You can also create an access token there (for Claude Code); it is shown only once.

The same from the command line:

```bash
docker compose exec mathub php tools/mcp-token.php list
docker compose exec mathub php tools/mcp-token.php revoke <id>
```

The list shows both Option B tokens (`token`) and claude.ai approvals (`oauth`). Revoke an `oauth` entry and Claude loses access at once. Also remove the connector in claude.ai if you no longer want it listed. Access tokens expire after 1 hour and renew automatically for up to 30 days.

## Troubleshooting

| What you see | Likely cause and fix |
|---|---|
| claude.ai says it can't reach the server | The address is not public https, or a firewall blocks it. Step 1 must work from outside your network. |
| Connect opens an error page "Cannot connect" | The redirect address didn't match. Remove the connector in Claude and add it again. |
| "Wrong username or password" | Use the teacher account. After 8 failures you are blocked for 15 minutes. |
| The approval page shows `http://` links or the wrong host | Set `MATHUB_PUBLIC_URL`, restart, and re-add the connector. |
| Claude connects but says there are no tools | Switch MatHub on in the chat's tools menu. |
| 401 after it worked before | The approval was revoked, or the refresh token expired (30 days). Press Connect again. |
| `Unknown submission` or nothing to grade | Only submissions with status "To mark" can receive drafts. Check the exam's Results tab. |
| Drafts don't appear in the marking screen | Reload the page, and check that the dashboard was rebuilt with the latest version. |

## Good to know

- Claude reads what students typed. If a student writes their own name in an answer, Claude can see it.
- The grading is Claude's suggestion. Check it, especially for essays, drawings and partial credit.
- Student answers go to Claude: make sure your school allows that.
- What the server can and cannot do is checked by `php tests/mcp_isolation.php`.
