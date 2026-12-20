/**
 * ===========================================================================
 * UNIVERSITY INTERNSHIP MANAGEMENT SYSTEM
 * Google Forms generator + submission webhook
 * ===========================================================================
 *
 * Paste this whole file into script.google.com and run setUp() once. It will:
 *
 *   1. create both assessment forms, question for question
 *   2. attach the on-submit trigger that posts answers back to the portal
 *   3. print the two prefill URLs you paste into includes/webhook_config.php
 *
 * You never build a form by hand, and the forms cannot drift out of step with
 * the PHP, because both are generated from the same question list.
 *
 * ---------------------------------------------------------------------------
 * WHY A TUNNEL IS NEEDED
 * ---------------------------------------------------------------------------
 * The form lives on Google's servers. When someone submits it, the script
 * below runs on Google's servers too — and from there, "localhost" means
 * Google's own machine, not yours. There is no route from Google to a laptop
 * running XAMPP.
 *
 * ngrok gives that laptop a public address and forwards anything arriving
 * there to port 80 on your machine. Nothing is deployed: the database, the
 * PHP, the Python matching engines and the uploaded files all stay where they
 * are. Only the reply coming back from Google needs somewhere to land.
 *
 *     ngrok http 80
 *
 * It prints a line like
 *
 *     Forwarding  https://a1b2-93-45-6-7.ngrok-free.app -> http://localhost:80
 *
 * That https address is your WEBHOOK_URL below, with the path appended:
 *
 *     https://a1b2-93-45-6-7.ngrok-free.app/Internship/form-receiver.php
 *
 * On the free plan that address changes every time ngrok restarts. That is
 * why the URL is stored in Script Properties and not written into the code:
 * when it changes, run setWebhookUrl() again — the forms themselves do not
 * need rebuilding.
 * ===========================================================================
 */


/* ===========================================================================
 * 1. CONFIGURATION — edit these two, then run setUp()
 * ======================================================================== */

/** Your ngrok address plus the receiver path. No trailing slash. */
var WEBHOOK_URL = 'https://atlas-kitten-ocean.ngrok-free.dev/Internship/form-receiver.php';

/** Must match WEBHOOK_SECRET in includes/webhook_config.php, exactly. */
var WEBHOOK_SECRET = 'unime-internship-E2G2iG0O56N1YT4r0X8x8Tk9';


/* ===========================================================================
 * 2. THE QUESTIONS
 *
 * A mirror of includes/assessment_forms.php. The ids are the contract with
 * the PHP side; the wording is not. Change a question here and in the PHP,
 * then run setUp() again to build fresh forms.
 * ======================================================================== */

var SCALE = ['4 — Excellent', '3 — Good', '2 — Average', '1 — Poor', 'x — Not applicable'];

var FORMS = {
  company_evaluation: {
    title: 'Internship assessment form',
    intro: 'Completed by whoever supervised the intern at the host institution. '
         + 'This form covers one placement and takes about five minutes.\n\n'
         + 'The reference code at the top identifies the placement and is filled '
         + 'in from your link — please leave it as it is. If you supervise more '
         + 'than one intern, open the link sent for that student.',
    questions: [
      { id: 'respondent',  type: 'text',     label: 'Your name and role at the host institution', required: true },
      { id: 'student',     type: 'text',     label: 'Name of the student you are assessing', required: true },
      { id: 'placement',   type: 'text',     label: 'Name of the internship / placement', required: true },
      { id: 'aims',        type: 'textarea', label: 'What were the aims and goals of this internship?', required: true },
      { id: 'fulfilled',   type: 'scale',    label: 'Have those aims and goals been fulfilled?', required: true },
      { id: 'capability',  type: 'grid',     label: 'Student capability assessment', required: true,
        rows: [
          ['adaptation', 'Adaptation to the working environment'],
          ['colleagues', 'Colleagues and co-workers interactions'],
          ['teamwork',   'Team working'],
          ['motivation', 'Interests and motivations'],
          ['understand', 'Task understanding'],
          ['autonomy',   'Task implementation independence'],
          ['planning',   'Task planning and management']
        ] },
      { id: 'overall',     type: 'scale',    label: 'Is the internship satisfactory overall?', required: true },
      { id: 'host_again',  type: 'choice',   label: 'Would you host another intern from the same programme?',
        required: true,
        options: [['yes', 'Yes'], ['maybe', 'Possibly'], ['no', 'No']] },
      { id: 'preparation', type: 'scale',    label: 'Was the intern’s academic preparation adequate for the role?', required: true },
      { id: 'remarks',     type: 'textarea', label: 'Remarks for the University', required: false }
    ]
  },

  professor_assessment: {
    title: 'Academic tutor assessment',
    intro: 'Completed by the student’s academic tutor at the University.\n\n'
         + 'Please do not change the reference code at the top.',
    questions: [
      { id: 'respondent', type: 'text',     label: 'Your name', required: true },
      { id: 'student',     type: 'text',     label: 'Name of the student you are assessing', required: true },
      { id: 'placement',   type: 'text',     label: 'Name of the internship / placement', required: true },
      { id: 'objectives', type: 'scale',    label: 'Were the academic learning objectives met?', required: true },
      { id: 'report',     type: 'scale',    label: 'Quality of the student’s final report', required: true },
      { id: 'engagement', type: 'scale',    label: 'Engagement and independence shown during the internship', required: true },
      { id: 'alignment',  type: 'scale',    label: 'Alignment between the work done and the agreed project', required: true },
      { id: 'outcome',    type: 'choice',   label: 'Proposed outcome', required: true,
        options: [['pass_distinction', 'Pass with distinction'],
                  ['pass', 'Pass — requirements met'],
                  ['revise', 'Needs further work']] },
      { id: 'comments',   type: 'textarea', label: 'Comments', required: false }
    ]
  }
};

/**
 * The one field filled in from the link.
 *
 * Student and placement used to live here too, prefilled from the link so the
 * respondent could see which internship they were assessing. They never
 * populated reliably, and a prefilled field that comes up blank is worse than
 * no prefill at all — it reads as broken. They are ordinary required
 * questions now: we ask, and the person answers, like every other question.
 *
 * The reference code stays automatic because it is not something a human
 * could type. It carries a validation pattern so a mangled one is refused by
 * the form rather than silently posting to nowhere.
 */
var LOCKED = [
  { key: 'token', label: 'Reference code', required: true,
    help: 'Filled in automatically from your invitation link. Please do not change it.',
    placeholder: '__TOKEN__', pattern: '^[0-9a-fA-F]{32}$',
    patternHelp: 'That is not a valid reference code. Re-open the link you were sent.' }
];

var TOKEN_LABEL = 'Reference code';


/* ===========================================================================
 * 3. SETUP — run this one function
 * ======================================================================== */

/**
 * Builds both forms, attaches the triggers, and logs the prefill URLs.
 *
 * Safe to run again: it creates new forms each time rather than editing the
 * old ones, because an edited form with live responses is harder to reason
 * about than a fresh one. Delete the old forms from your Drive afterwards.
 */
function setUp() {
  if (WEBHOOK_URL.indexOf('PASTE-YOUR-NGROK') !== -1) {
    throw new Error('Set WEBHOOK_URL at the top of the script first (see the ngrok notes).');
  }

  var props = PropertiesService.getScriptProperties();
  props.setProperty('WEBHOOK_URL', WEBHOOK_URL);
  props.setProperty('WEBHOOK_SECRET', WEBHOOK_SECRET);

  var report = ['', '================ PASTE INTO includes/webhook_config.php ================', ''];

  for (var kind in FORMS) {
    var built = buildForm_(kind, FORMS[kind]);
    report.push("    '" + kind + "' => '" + (built.prefill || 'COULD NOT BUILD') + "',");
    report.push('        edit the form:  ' + built.editUrl);
    if (built.skipped && built.skipped.length) {
      report.push('        NOTE: could not prefill ' + built.skipped.join(', ')
                  + ' — the form still works, those fields stay blank.');
    }
    report.push('');
  }

  report.push('========================================================================');
  report.push('Webhook target: ' + WEBHOOK_URL);
  report.push('Restarted ngrok? Run setWebhookUrl() — the forms stay as they are.');

  var text = report.join('\n');
  Logger.log(text);
  return text;
}

/**
 * Point the existing forms at a new address, without rebuilding them.
 *
 * ngrok hands out a different subdomain every restart on the free plan, so
 * this is the function you will actually run day to day. Edit WEBHOOK_URL at
 * the top first.
 */
function setWebhookUrl() {
  PropertiesService.getScriptProperties().setProperty('WEBHOOK_URL', WEBHOOK_URL);
  Logger.log('Webhook target is now: ' + WEBHOOK_URL);
  return WEBHOOK_URL;
}

/** Creates one form from its definition and returns its URLs. */
function buildForm_(kind, def) {
  var form = FormApp.create(def.title);
  form.setDescription(def.intro)
      .setCollectEmail(false)
      .setAllowResponseEdits(false)
      .setShowLinkToRespondAgain(false)
      .setConfirmationMessage(
        'Thank you. Your assessment has been recorded and sent to the University.');

  // The automatic fields come first: the reference code that routes the
  // answers, and the student and placement they are about, so the respondent
  // can see at a glance that they have the right form in front of them.
  LOCKED.forEach(function (f) {
    var item = form.addTextItem().setTitle(f.label).setHelpText(f.help)
                   .setRequired(f.required === true);
    if (f.pattern) {
      item.setValidation(
        FormApp.createTextValidation()
               .requireTextMatchesPattern(f.pattern)
               .setHelpText(f.patternHelp)
               .build());
    }
  });

  def.questions.forEach(function (q) {
    if (q.type === 'text') {
      form.addTextItem().setTitle(q.label).setRequired(!!q.required);

    } else if (q.type === 'textarea') {
      form.addParagraphTextItem().setTitle(q.label).setRequired(!!q.required);

    } else if (q.type === 'scale') {
      form.addMultipleChoiceItem()
          .setTitle(q.label)
          .setChoiceValues(SCALE)
          .setRequired(!!q.required);

    } else if (q.type === 'choice') {
      form.addMultipleChoiceItem()
          .setTitle(q.label)
          .setChoiceValues(q.options.map(function (o) { return o[1]; }))
          .setRequired(!!q.required);

    } else if (q.type === 'grid') {
      form.addGridItem()
          .setTitle(q.label)
          .setRows(q.rows.map(function (r) { return r[1]; }))
          .setColumns(SCALE)
          .setRequired(!!q.required);
    }
  });

  // One trigger per form. onFormSubmit works out which form fired it.
  ScriptApp.newTrigger('onFormSubmit').forForm(form).onFormSubmit().create();

  // Remember which kind this form is, so the submit handler knows what to
  // send without us having to match on the title.
  PropertiesService.getScriptProperties().setProperty('KIND_' + form.getId(), kind);

  var tpl = prefillTemplate_(form);
  return {
    editUrl: form.getEditUrl(),
    prefill: tpl ? tpl.url : null,
    skipped: tpl ? tpl.skipped : ['every field']
  };
}

/**
 * Build the prefill URL template, one field at a time.
 *
 * Google does not expose an item's entry id, so the only way to learn it is
 * to generate a real prefilled URL and read the parameter back out. The first
 * version of this filled every field at once with sentinel values and then
 * string-replaced them, which silently produced a template carrying only the
 * reference code — the two other sentinels never came back out, and because
 * the resulting fields were required, the forms could not be submitted.
 *
 * This version asks for one field at a time, so each entry id is read from a
 * URL that can only contain that one parameter. There is nothing to match up
 * and nothing to mis-replace. A field whose id cannot be read is left out of
 * the template entirely rather than written in broken.
 */
function prefillTemplate_(form) {
  var base = null;
  var params = [];
  var skipped = [];

  LOCKED.forEach(function (f) {
    var id = entryIdFor_(form, f);
    if (!id) { skipped.push(f.label); return; }
    if (!base) base = id.base;
    params.push('entry.' + id.entry + '=' + f.placeholder);
  });

  if (!base) return null;

  return {
    url: base + '?usp=pp_url&' + params.join('&'),
    skipped: skipped
  };
}

/**
 * The entry id of one item, read from a URL prefilling only that item.
 *
 * Returns the form's base URL alongside it, since both come out of the same
 * string and parsing it twice would be the kind of duplication that drifts.
 */
function entryIdFor_(form, f) {
  var items = form.getItems(FormApp.ItemType.TEXT);
  var item = null;

  for (var i = 0; i < items.length; i++) {
    if (items[i].getTitle() === f.label) { item = items[i].asTextItem(); break; }
  }
  if (!item) return null;

  // A validated field refuses a value that does not match its pattern, so the
  // probe for the reference code has to look like a reference code.
  var probe = f.pattern ? '0123456789abcdef0123456789abcdef' : 'PROBE';

  var url;
  try {
    url = form.createResponse().withItemResponse(item.createResponse(probe)).toPrefilledUrl();
  } catch (err) {
    Logger.log('Could not read the entry id for "' + f.label + '": ' + err);
    return null;
  }

  var m = url.match(/[?&](entry\.[0-9]+)=/);
  if (!m) return null;

  return {
    entry: m[1].substring('entry.'.length),
    base: url.split('?')[0]
  };
}


/* ===========================================================================
 * 4. THE WEBHOOK — runs on every submission
 * ======================================================================== */

/**
 * Posts one submission to the portal.
 *
 * Answers are sent keyed by the ids in FORMS, not by question title, so the
 * wording of a question can change without anything downstream noticing.
 * Scale answers go as "4 — Excellent"; the PHP reduces them to the code.
 */
function onFormSubmit(e) {
  var props  = PropertiesService.getScriptProperties();
  var form   = e.source;
  var kind   = props.getProperty('KIND_' + form.getId());
  if (!kind || !FORMS[kind]) {
    Logger.log('Unknown form; nothing sent. Run setUp() to rebuild.');
    return;
  }

  var def   = FORMS[kind];
  var byId  = {};
  def.questions.forEach(function (q) { byId[q.label] = q; });

  var token = '';
  var answers = {};
  var submittedBy = 'Unknown';

  e.response.getItemResponses().forEach(function (ir) {
    var title = ir.getItem().getTitle();
    var value = ir.getResponse();

    if (title === TOKEN_LABEL) { token = String(value).trim(); return; }

    var q = byId[title];
    if (!q) return;

    if (q.type === 'grid') {
      // A grid answers as an array, one entry per row, in the order set.
      var rows = {};
      (value || []).forEach(function (v, i) {
        if (v && q.rows[i]) rows[q.rows[i][0]] = v;
      });
      answers[q.id] = rows;

    } else if (q.type === 'choice') {
      // Send the stored key, not the label the respondent saw.
      var key = '';
      q.options.forEach(function (o) { if (o[1] === value) key = o[0]; });
      answers[q.id] = key;

    } else {
      answers[q.id] = value;
      if (q.id === 'respondent' && String(value).trim() !== '') {
        submittedBy = String(value).trim();
      }
    }
  });

  if (!token) {
    Logger.log('No reference code in the response; cannot tell which placement. Nothing sent.');
    return;
  }

  answers._date = Utilities.formatDate(new Date(), Session.getScriptTimeZone(), 'yyyy-MM-dd');
  answers._via  = 'google_form';

  var payload = {
    secret:       props.getProperty('WEBHOOK_SECRET') || WEBHOOK_SECRET,
    token:        token,
    kind:         kind,
    submitted_by: submittedBy,
    answers:      answers
  };

  var url = props.getProperty('WEBHOOK_URL') || WEBHOOK_URL;
  var result = postWithRetry_(url, payload);
  Logger.log('POST ' + url + ' -> ' + result);
}

/**
 * POST the payload, retrying briefly on failure.
 *
 * A tunnel to a laptop is not a datacentre: it can be mid-restart, or the
 * machine asleep. A submission lost to a two-second outage would have to be
 * chased by hand, so three attempts with a pause between them is worth the
 * few lines. muteHttpExceptions keeps a 4xx from throwing, so a rejected
 * submission is logged rather than silently retried forever.
 */
function postWithRetry_(url, payload) {
  var options = {
    method: 'post',
    contentType: 'application/json',
    payload: JSON.stringify(payload),
    muteHttpExceptions: true,
    // ngrok shows browsers an interstitial page on its free plan; this header
    // tells it we are not a browser and want the real response.
    headers: { 'ngrok-skip-browser-warning': 'true' }
  };

  for (var attempt = 1; attempt <= 3; attempt++) {
    try {
      var res  = UrlFetchApp.fetch(url, options);
      var code = res.getResponseCode();
      if (code === 200) return '200 OK ' + res.getContentText();

      // A 4xx is a decision, not a hiccup: a wrong secret or an unknown token
      // will fail the same way three times. Stop and say so.
      if (code >= 400 && code < 500) {
        return code + ' rejected: ' + res.getContentText();
      }
      Logger.log('Attempt ' + attempt + ' got HTTP ' + code);
    } catch (err) {
      Logger.log('Attempt ' + attempt + ' failed: ' + err);
    }
    if (attempt < 3) Utilities.sleep(2000 * attempt);
  }
  return 'failed after 3 attempts — is ngrok running, and is WEBHOOK_URL current?';
}


/* ===========================================================================
 * 5. DIAGNOSTICS
 * ======================================================================== */

/**
 * Sends a fake submission so you can check the tunnel without filling a form.
 *
 * Put a real token in it — any placement sitting at the final-documents stage
 * will do — and watch it move in the portal. With a made-up token the portal
 * answers 404, which still proves the round trip works.
 */
function testConnection() {
  var props = PropertiesService.getScriptProperties();
  var url   = props.getProperty('WEBHOOK_URL') || WEBHOOK_URL;

  var result = postWithRetry_(url, {
    secret:       props.getProperty('WEBHOOK_SECRET') || WEBHOOK_SECRET,
    token:        'not-a-real-token',
    kind:         'company_evaluation',
    submitted_by: 'Connection test',
    answers:      { note: 'test' }
  });

  var verdict;
  if (result.indexOf('200') === 0)       verdict = 'Reached the portal and it accepted the token.';
  else if (result.indexOf('404') === 0)  verdict = 'Reached the portal. It rejected the fake token, which is correct — the tunnel works.';
  else if (result.indexOf('401') === 0)  verdict = 'Reached the portal, but the secret does not match webhook_config.php.';
  else                                   verdict = 'Did not reach the portal. Is ngrok running? Is WEBHOOK_URL current?';

  Logger.log(verdict + '\n\nRaw: ' + result);
  return verdict;
}
