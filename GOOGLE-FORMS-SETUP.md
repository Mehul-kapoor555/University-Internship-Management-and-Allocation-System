# Connecting real Google Forms

Both assessments — the host supervisor's and the academic tutor's — can be
real Google Forms. Nothing is deployed: the database, the PHP and the Python
matching engines all stay on your machine. Only the *reply* coming back from
Google needs somewhere to land, and ngrok provides that.

Until you do this, form links open the portal's own form instead. That form
asks the same questions and feeds the same lifecycle, so the system works
either way.

---

## Why a tunnel is needed at all

The form lives on Google's servers. When someone submits it, the script that
sends the answers back **also runs on Google's servers** — and from there,
`localhost` means Google's own machine, not yours. There is no route from
Google to a laptop running XAMPP.

```
   Supervisor                Google                      Your laptop
   ──────────                ──────                      ───────────
   opens link   ──────────▶  Form (public)
   submits      ──────────▶  Apps Script
                                  │  POST
                                  ▼
                             ngrok address  ──────────▶  form-receiver.php
                             (public)        tunnel      → lifecycle advances
```

ngrok gives your laptop a public https address and forwards everything that
arrives there to port 80 on your machine. That is the only missing link.

---

## Step 1 — Start the tunnel

Download ngrok from `ngrok.com/download`, make a free account, and run the
authtoken command it shows you once. Then, with XAMPP running:

```
ngrok http 80
```

It prints something like:

```
Forwarding   https://a1b2-93-45-6-7.ngrok-free.app -> http://localhost:80
```

Check it in a browser: `https://a1b2-....ngrok-free.app/Internship/` should
show your portal. You will see an ngrok interstitial page the first time —
click through it. (The Apps Script skips it with a header, so it never sees
that page.)

**Leave the terminal open.** Closing it closes the tunnel.

---

## Step 2 — Set the shared secret

Open `includes/webhook_config.php` and change `WEBHOOK_SECRET` to a long
random string. This is what stops anyone who finds your public address from
driving the lifecycle themselves.

---

## Step 3 — Generate the forms

1. Go to **script.google.com** → **New project**.
2. Delete whatever is in the editor and paste all of
   `tools/google-forms-setup.gs`.
3. At the top of the script, set:
   - `WEBHOOK_URL` to your ngrok address **plus** `/Internship/form-receiver.php`
   - `WEBHOOK_SECRET` to the exact string you just put in the PHP
4. Run `setUp`. Google will ask you to authorise the script — it needs
   permission to create forms and to make outbound requests. Approve it.
5. Open **View → Logs**. It prints two lines ready to paste.

The script creates both forms, adds every question, attaches the submit
trigger, and works out each form's prefill URL. You never build a form by
hand.

---

## Step 4 — Tell the portal where the forms are

Paste the two lines from the log into `FORM_URLS` in
`includes/webhook_config.php`:

```php
define('FORM_URLS', [
    'company_evaluation'   => 'https://docs.google.com/forms/d/e/XXXX/viewform?usp=pp_url&entry.1111111111=',
    'professor_assessment' => 'https://docs.google.com/forms/d/e/YYYY/viewform?usp=pp_url&entry.2222222222=',
]);
```

Every form link in the portal now opens the real Google Form, with the
placement's reference code already filled in.

---

## Step 5 — Check it

In the Apps Script editor, run `testConnection`. It posts a fake submission
and tells you what happened:

| What the log says | What it means |
|---|---|
| Rejected the fake token | **Working.** The tunnel is up and the secret matches |
| Secret does not match | The two `WEBHOOK_SECRET` values differ |
| Did not reach the portal | ngrok is not running, or `WEBHOOK_URL` is stale |

Then do it for real: take a placement to the final-documents stage, open the
form link, submit it, and watch the placement move.

---

## The one thing that will bite you

**On the free plan, ngrok's address changes every time you restart it.**

When that happens the forms keep working — they are on Google's side — but
their replies go to an address that no longer exists. Fix it in two steps:

1. Put the new address in `WEBHOOK_URL` at the top of the Apps Script
2. Run `setWebhookUrl`

That is all. Do **not** run `setUp` again; it would build a second pair of
forms and the URLs in your PHP would point at the old ones.

A paid ngrok plan gives you a fixed subdomain and this stops happening.

---

## What arrives, and what the portal does with it

The Apps Script sends the answers keyed by question id, so the wording of a
question can change without anything downstream noticing:

```json
{
  "secret": "...",
  "token": "a1b2c3...",
  "kind": "company_evaluation",
  "submitted_by": "Dr. Rossi, Lab Manager",
  "answers": {
    "respondent": "Dr. Rossi, Lab Manager",
    "fulfilled": "4 — Excellent",
    "capability": { "adaptation": "4 — Excellent", "teamwork": "3 — Good" },
    "host_again": "maybe",
    "_via": "google_form"
  }
}
```

`form-receiver.php` reduces those to bare codes, so a Google submission and a
portal submission are stored identically. The answers then become a PDF on the
letterhead in the placement's documents, and the lifecycle advances.

---

## Changing the questions

The questions exist twice: in `includes/assessment_forms.php` and in the
`FORMS` block of `tools/google-forms-setup.gs`. **The ids are the contract;
the wording is not.** Change a question in both files, then run `setUp` again
to build fresh forms and paste the new URLs into the PHP.

Two copies is the price of the forms living on someone else's servers.

---

## No signatures

Google Forms cannot capture one, so neither form asks for a signature. Each
asks for the respondent's name instead, and the generated PDF records it as
"Completed by" rather than presenting it as a signature.

What a submission actually proves is possession of the link — which is why
the token is 32 random hex characters and is never shown in a list. The
signature chain that matters is on the placement agreement, where it is drawn
by a logged-in user.
