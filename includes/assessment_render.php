<?php
/**
 * Shared helpers for the assessment forms.
 *
 * The scale and the questions live in one place so the web form, the Google
 * Form generator and the generated PDF all read the same definition rather
 * than each carrying its own copy.
 */

/** The scheda's four-point scale, plus "not applicable". */
function assessmentScale(): array
{
    return [
        '4' => 'Excellent',
        '3' => 'Good',
        '2' => 'Average',
        '1' => 'Poor',
        'x' => 'Not applicable',
    ];
}

/**
 * The scale codes as strings.
 *
 * array_map('strval') is not decoration: PHP silently turns the numeric keys
 * '4','3','2','1' into integers, so a strict comparison against a posted "4"
 * fails and every valid score is thrown away as invalid.
 */
function assessmentScaleCodes(): array
{
    return array_map('strval', array_keys(assessmentScale()));
}

/** How a scale choice is worded on a Google Form: "4 — Excellent". */
function assessmentScaleChoices(): array
{
    $out = [];
    foreach (assessmentScale() as $code => $label) {
        $out[(string)$code] = $code . ' — ' . $label;
    }
    return $out;
}

/** Every question definition, keyed by form kind. */
function assessmentForms(): array
{
    static $forms = null;
    if ($forms === null) {
        $forms = require __DIR__ . '/assessment_forms.php';
    }
    return $forms;
}

function assessmentForm(string $kind): ?array
{
    return assessmentForms()[$kind] ?? null;
}

/**
 * Reduce an answer to its scale code.
 *
 * A Google Form sends back the choice as it is worded on screen ("4 —
 * Excellent"); this project's own form sends the bare code. Both mean the
 * same thing, so both are accepted and stored the same way. Without this the
 * two front ends would quietly disagree about what a score looks like.
 */
function assessmentScaleCode($value): string
{
    $v = trim((string)$value);
    if ($v === '') return '';
    $v = trim(explode('—', str_replace('-', '—', $v))[0]);
    return in_array($v, assessmentScaleCodes(), true) ? $v : '';
}

/** The same leniency for a choice question: accept the key or its label. */
function assessmentChoiceKey(array $q, $value): string
{
    $v = trim((string)$value);
    if ($v === '') return '';
    if (array_key_exists($v, $q['options'])) return $v;
    foreach ($q['options'] as $key => $label) {
        if (strcasecmp($label, $v) === 0) return (string)$key;
    }
    return '';
}

/**
 * Turn posted fields into the answers object the webhook carries.
 *
 * Grid rows arrive as capability[rowkey]; everything else is a flat field.
 * Anything not in the definition is dropped, so a hand-crafted POST cannot
 * smuggle extra keys into the stored record.
 *
 * @return array{answers:array, missing:array} missing lists required ids left blank
 */
function assessmentCollect(array $form, array $post): array
{
    $answers = [];
    $missing = [];

    foreach ($form['questions'] as $q) {
        $id = $q['id'];

        if ($q['type'] === 'grid') {
            $rows = [];
            foreach (array_keys($q['rows']) as $rowKey) {
                $code = assessmentScaleCode($post[$id][$rowKey] ?? '');
                if ($code !== '') $rows[$rowKey] = $code;
            }
            if (!empty($q['required']) && count($rows) !== count($q['rows'])) {
                $missing[] = $id;
            }
            $answers[$id] = $rows;
            continue;
        }

        $v = $post[$id] ?? '';
        if ($q['type'] === 'scale')  $v = assessmentScaleCode($v);
        elseif ($q['type'] === 'choice') $v = assessmentChoiceKey($q, $v);
        else $v = trim((string)$v);

        if ($v === '' && !empty($q['required'])) $missing[] = $id;
        $answers[$id] = $v;
    }

    return ['answers' => $answers, 'missing' => $missing];
}

/** Human-readable value of one answer, for printing. */
function assessmentReadable(array $q, $value): string
{
    if ($q['type'] === 'scale') {
        $code = assessmentScaleCode($value);
        return $code === '' ? '—' : $code . ' — ' . assessmentScale()[$code];
    }
    if ($q['type'] === 'choice') {
        $key = assessmentChoiceKey($q, $value);
        return $key === '' ? '—' : $q['options'][$key];
    }
    $value = trim((string)$value);
    return $value === '' ? '—' : $value;
}
