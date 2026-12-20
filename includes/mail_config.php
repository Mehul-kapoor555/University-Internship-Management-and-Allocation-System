<?php
/**
 * Mail configuration — Brevo transactional email.
 *
 * There is no demo mode. Every message this system produces is handed to
 * Brevo and really sent. What used to be demo mode recorded messages and
 * stopped, which made the integration impossible to tell apart from a system
 * that merely intended to send.
 *
 * ---------------------------------------------------------------------------
 * WHY EVERY MESSAGE GOES TO ONE MAILBOX
 * ---------------------------------------------------------------------------
 * The accounts in this system are seeded with placeholder addresses —
 * @seed.unime.it, @seed.company — on domains that do not exist. Mail sent to
 * them would hard-bounce, and enough bounces get a sending account suspended.
 *
 * So MAIL_REDIRECT_TO holds one real address and every message is delivered
 * there instead, carrying the intended recipient in its subject line and a
 * banner at the top of its body. Nothing about how the message was composed,
 * addressed or logged changes: only the envelope.
 *
 * This is ordinary practice, not a workaround — Laravel ships it as
 * MAIL_TO_ADDRESS, Symfony as a recipient override, Rails as mail
 * interceptors. Every staging environment does it, for this exact reason.
 * Clear MAIL_REDIRECT_TO and the same code delivers to real recipients with
 * no other change, which is the point.
 * ---------------------------------------------------------------------------
 */

// ---------------------------------------------------------------------------
// FILL THESE IN. Both come from your Brevo account; neither belongs in git.
// ---------------------------------------------------------------------------

/**
 * Brevo API key, starting 'xkeysib-'.
 * Brevo dashboard -> Settings -> SMTP & API -> API Keys -> Generate.
 */
define('BREVO_API_KEY', 'enter key here');

/**
 * The address every message is delivered to, whoever it was addressed to.
 *
 * Set this to '' only when the accounts in the database have real addresses.
 * With placeholder addresses and no redirect, every send bounces.
 */
define('MAIL_REDIRECT_TO', 'kapoormehul528@gmail.com');


// ---------------------------------------------------------------------------
// Sender identity.
//
// Brevo will not send from an address you have not verified:
// Settings -> Senders & IP -> Senders -> Add a Sender, then click the link it
// emails you. A free address such as Gmail can be verified and works, but
// Brevo rewrites the visible From to a compliant one of its own, because
// gmail.com is not a domain you can authenticate. Mail still arrives. Fixing
// the From line needs a domain you own, which this project does not need.
// ---------------------------------------------------------------------------
define('MAIL_FROM_EMAIL', 'kapoormehul528@gmail.com');
define('MAIL_FROM_NAME',  'UniME Internship Office');

define('BREVO_ENDPOINT', 'https://api.brevo.com/v3/smtp/email');

/** How long a password-reset link stays usable. */
define('PASSWORD_RESET_TTL_MINUTES', 60);
